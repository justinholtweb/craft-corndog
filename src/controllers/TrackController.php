<?php

namespace justinholtweb\corndog\controllers;

use craft\helpers\UrlHelper;
use craft\web\Controller;
use justinholtweb\corndog\Plugin;
use yii\web\Response;

/**
 * The two endpoints an email talks to: the pixel and the link redirect.
 *
 * Anonymous by definition — the request comes from a stranger’s mail client or browser, which has
 * no session here and never will.
 */
class TrackController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public $enableCsrfValidation = false;

    public function actionOpen(string $key): Response
    {
        Plugin::getInstance()->getTracking()->recordOpen($key);

        // The pixel is returned whether or not the key matched anything. A tracking endpoint that
        // 404s for unknown keys tells anyone who asks which keys are real.
        $this->response->format = Response::FORMAT_RAW;
        $this->response->getHeaders()
            ->set('Content-Type', 'image/gif')
            ->set('Content-Disposition', 'inline')
            ->set('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->set('Pragma', 'no-cache');
        $this->response->content = Plugin::getInstance()->getTracking()->getPixel();

        return $this->response;
    }

    public function actionClick(string $key): Response
    {
        $tracking = Plugin::getInstance()->getTracking();
        $signed = (string)$this->request->getQueryParam('u', '');
        $url = $signed !== '' ? $tracking->validateClickTarget($signed) : null;

        if ($url === null) {
            // An unsigned or tampered target is never followed. Redirecting to whatever the query
            // string says would turn this into an open redirect on the site’s own domain, which is
            // precisely what a phishing campaign goes looking for.
            return $this->redirect(UrlHelper::siteUrl());
        }

        $tracking->recordClick($key, $url);

        return $this->redirect($url);
    }
}
