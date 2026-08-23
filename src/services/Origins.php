<?php

namespace justinholtweb\corndog\services;

use Craft;
use craft\base\Component;
use craft\mail\Message as CraftMessage;
use craft\queue\JobInterface;
use justinholtweb\corndog\models\Origin;
use justinholtweb\corndog\Plugin;
use ReflectionClass;
use Throwable;
use Twig\Template as TwigTemplate;
use yii\mail\MessageInterface;

/**
 * Works out what asked for an email to be sent.
 *
 * There is no API for this: Craft’s mailer is handed a message, not a reason. So the reason is
 * read off the call stack at the moment of the send, which is the only place it exists. The plugin
 * this one is modelled on sells the same answer as a premium add-on.
 */
class Origins extends Component
{
    /**
     * Deep enough to get past Yii’s event plumbing and into the caller, shallow enough that a
     * runaway trace on a busy site costs nothing worth measuring.
     */
    private const MAX_FRAMES = 60;

    /**
     * Frames that are the mail machinery itself, not the reason for the send.
     */
    private const IGNORED_PREFIXES = [
        'justinholtweb\\corndog\\',
        'yii\\mail\\',
        'yii\\symfonymailer\\',
        'yii\\base\\Component',
        'yii\\base\\Event',
        'yii\\base\\Action',
        'yii\\base\\InlineAction',
        'craft\\mail\\',
        'craft\\helpers\\MailerHelper',
        'Symfony\\Component\\Mailer\\',
        'Symfony\\Component\\Mime\\',

        // Twig's own plumbing. A `{{ craft.app.mailer.send(…) }}` in a template calls through
        // `CoreExtension::getAttribute()`, so without this the answer to “where did this email
        // come from” is “Twig”, one frame short of the template that actually sent it.
        'Twig\\',

        // Craft swaps Twig's attribute accessor for its own, so this is the same frame again.
        'craft\\helpers\\Template',
    ];

    /** @var array<string, array{handle: string, name: string}>|null */
    private ?array $pluginNamespaces = null;

    public function detect(MessageInterface $message): Origin
    {
        $origin = new Origin();
        $origin->context = $this->context();

        try {
            $this->readStack($origin);
        } catch (Throwable $e) {
            // Attribution is a nicety. Never let it cost anybody an email.
            Craft::warning('Could not work out where an email came from: ' . $e->getMessage(), 'corndog');
        }

        // Corndog's own sends say so in a header, which beats anything on the stack: the frames
        // that would attribute them are this plugin's, and this plugin is skipped by design.
        $stamp = $this->stamp($message);

        if ($stamp !== null) {
            $origin->type = Origin::TYPE_PLUGIN;
            $origin->handle = 'corndog';
            $origin->label = match ($stamp) {
                'resend' => Craft::t('corndog', 'Corndog — resend'),
                'alert' => Craft::t('corndog', 'Corndog — failure alert'),
                default => Craft::t('corndog', 'Corndog — test message'),
            };

            return $origin;
        }

        // A system message key is better evidence than anything on the stack — it is Craft telling
        // us exactly which of its own emails this is.
        if ($message instanceof CraftMessage && $message->key !== null) {
            $origin->type = Origin::TYPE_SYSTEM;
            $origin->handle ??= 'craft';
            $origin->label = Craft::t('corndog', 'System message: {key}', ['key' => $message->key]);
        }

        $origin->label ??= Craft::t('corndog', 'Unknown');

        return $origin;
    }

    private function stamp(MessageInterface $message): ?string
    {
        if (!method_exists($message, 'getHeader')) {
            return null;
        }

        try {
            $values = $message->getHeader(Plugin::HEADER);
        } catch (Throwable) {
            return null;
        }

        return is_array($values) ? ($values[0] ?? null) : (is_string($values) ? $values : null);
    }

    private function readStack(Origin $origin): void
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_FRAMES);
        $caller = null;

        foreach ($frames as $frame) {
            $class = $frame['class'] ?? null;

            // Queue jobs are worth naming wherever they turn up in the stack: “Formie” is useful,
            // “Formie’s send-notification job” is what you actually go and look at.
            if ($class !== null && $origin->jobClass === null && is_subclass_of($class, JobInterface::class)) {
                $origin->jobClass = $class;
                $origin->context = Origin::CONTEXT_QUEUE;
            }

            if ($caller === null && $this->isCandidate($frame)) {
                $caller = $frame;
            }
        }

        if ($caller === null) {
            return;
        }

        $origin->class = $this->frameClass($caller);
        $origin->method = $caller['function'] ?? null;
        $origin->file = $caller['file'] ?? null;
        $origin->line = isset($caller['line']) ? (int)$caller['line'] : null;

        $template = $this->templateName($caller);

        if ($template !== null) {
            $origin->type = Origin::TYPE_TEMPLATE;
            $origin->label = Craft::t('corndog', 'Template: {template}', ['template' => $template]);
            $origin->template = $template;

            // The file and line on a template frame point into Twig's compiled cache, which is
            // a real path to a file nobody wants to open. The template name is the answer.
            $origin->file = null;
            $origin->line = null;

            return;
        }

        if ($origin->class === null) {
            // A plain function — `mail()` wrappers and one-off scripts land here.
            $origin->label = $origin->method ? $origin->method . '()' : null;

            return;
        }

        $plugin = $this->matchPlugin($origin->class);

        if ($plugin !== null) {
            $origin->type = Origin::TYPE_PLUGIN;
            $origin->handle = $plugin['handle'];
            $origin->label = $plugin['name'];

            return;
        }

        if (str_starts_with($origin->class, 'craft\\')) {
            $origin->type = Origin::TYPE_CRAFT;
            $origin->handle = 'craft';
            $origin->label = Craft::t('corndog', 'Craft — {class}', ['class' => $this->shortName($origin->class)]);

            return;
        }

        if (str_starts_with($origin->class, 'modules\\')) {
            $origin->type = Origin::TYPE_MODULE;
            $origin->label = Craft::t('corndog', 'Site module — {class}', ['class' => $this->shortName($origin->class)]);

            return;
        }

        $origin->label = $this->shortName($origin->class);
    }

    /**
     * The class a frame really belongs to.
     *
     * `debug_backtrace()` reports the class a method was *declared* in, so a plugin controller
     * that inherits `runAction()` shows up as `yii\base\Controller` and is attributed to Yii.
     * The bound object knows better.
     */
    private function frameClass(array $frame): ?string
    {
        $object = $frame['object'] ?? null;

        if (is_object($object) && !$object instanceof TwigTemplate) {
            return $object::class;
        }

        return $frame['class'] ?? null;
    }

    private function isCandidate(array $frame): bool
    {
        $class = $this->frameClass($frame);

        if ($class === null) {
            // Closures and plain functions have no class; a `call_user_func` frame is noise.
            return !in_array($frame['function'] ?? '', ['call_user_func', 'call_user_func_array', 'require', 'include', 'require_once', 'include_once'], true);
        }

        foreach (self::IGNORED_PREFIXES as $prefix) {
            if (str_starts_with($class, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Twig compiles templates into classes with generated names, so the frame says
     * `__TwigTemplate_9f3…::doDisplay` and the file is a cache path. The object knows its real
     * name, which is the only version of this that means anything to a human.
     */
    private function templateName(array $frame): ?string
    {
        $object = $frame['object'] ?? null;

        if ($object instanceof TwigTemplate) {
            $name = $object->getTemplateName();

            return $name !== '' ? $name : null;
        }

        return null;
    }

    /**
     * @return array{handle: string, name: string}|null
     */
    private function matchPlugin(string $class): ?array
    {
        $namespaces = $this->pluginNamespaces();
        $match = null;
        $matchedLength = 0;

        // Longest prefix wins, so a plugin namespaced inside another’s is still attributed right.
        foreach ($namespaces as $namespace => $plugin) {
            if (str_starts_with($class, $namespace) && strlen($namespace) > $matchedLength) {
                $match = $plugin;
                $matchedLength = strlen($namespace);
            }
        }

        return $match;
    }

    /**
     * @return array<string, array{handle: string, name: string}>
     */
    private function pluginNamespaces(): array
    {
        if ($this->pluginNamespaces !== null) {
            return $this->pluginNamespaces;
        }

        $this->pluginNamespaces = [];

        foreach (Craft::$app->getPlugins()->getAllPlugins() as $plugin) {
            try {
                $namespace = (new ReflectionClass($plugin))->getNamespaceName();
            } catch (Throwable) {
                continue;
            }

            if ($namespace === '') {
                continue;
            }

            $this->pluginNamespaces[$namespace . '\\'] = [
                'handle' => $plugin->handle,
                'name' => $plugin->name,
            ];
        }

        return $this->pluginNamespaces;
    }

    private function context(): string
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest()) {
            return Origin::CONTEXT_CONSOLE;
        }

        return Origin::CONTEXT_WEB;
    }

    private function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
