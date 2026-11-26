<?php

declare(strict_types=1);

namespace viesrood\cachekit\services;

use Craft;
use craft\web\Request;
use craft\web\Response;
use Throwable;
use viesrood\cachekit\Plugin;

class RequestService
{
    public function isCacheableRequest(): bool
    {
        $settings = Plugin::getInstance()->getSettings();
        if (!$settings->cachingEnabled) {
            return false;
        }

        $request = Craft::$app->getRequest();
        if (
            !$request instanceof Request
            || !$request->getIsSiteRequest()
            || !$request->getIsGet()
            || $request->getIsActionRequest()
            || $request->getIsAjax()
            || $this->hasPublicQueryString($request)
            // Een template mag zich voor het snapshot anders gedragen (een
            // formulier uitzetten); die variant hoort nooit in de live cache.
            || SnapshotService::isSnapshotRequest()
            || Plugin::getInstance()->getCache()->isExcludedSite((int)Craft::$app->getSites()->getCurrentSite()->id)
            || Craft::$app->getUser()->getIdentity() !== null
        ) {
            return false;
        }

        return Plugin::getInstance()->getCache()->isCacheableUri($request->getPathInfo());
    }

    /**
     * Een onbruikbaar cachepad of een kapot patroon mag nooit de pagina zelf
     * slopen: zonder caching werkt de site gewoon. In devMode gooien we wel
     * door, zodat een configuratiefout lokaal meteen zichtbaar is.
     */
    public function cacheResponse(Response $response): void
    {
        try {
            $this->doCacheResponse($response);
        } catch (Throwable $exception) {
            if (Craft::$app->getConfig()->getGeneral()->devMode) {
                throw $exception;
            }
            Craft::warning('CacheKit kon de respons niet cachen: ' . $exception->getMessage(), 'cachekit');
        }
    }

    private function doCacheResponse(Response $response): void
    {
        if (!$this->isCacheableRequest()) {
            return;
        }

        $request = Craft::$app->getRequest();
        $siteId = (int)Craft::$app->getSites()->getCurrentSite()->id;
        $uri = $request->getPathInfo();

        // Een serverfout is meestal tijdelijk: dan liever de vorige versie
        // laten staan dan een gat in de cache slaan.
        if ($response->getStatusCode() >= 500) {
            return;
        }

        $reason = $this->unfitReason($response);
        if ($reason !== null) {
            // De pagina bestaat niet meer, verwijst door of is niet (meer)
            // cachebaar. Een eerder gecachte versie zou Apache anders blijven
            // serveren, ook na een verversing.
            Plugin::getInstance()->getCache()->deleteUri($siteId, $uri);
            if ($reason === 'csrf') {
                Craft::warning(
                    "CacheKit heeft '/$uri' niet gecachet: de pagina bevat een CSRF-token. Gebruik craft.cachekit.csrfInput() in plaats van csrfInput().",
                    'cachekit',
                );
            }
            return;
        }

        /** @var string $content */
        $content = $response->content;
        Plugin::getInstance()->getCache()->save($siteId, $uri, $content);

        $response->getHeaders()->set('X-CacheKit', 'MISS');
        $response->getHeaders()->set('Cache-Control', 'no-cache');
        $response->getHeaders()->remove('Pragma');
        $response->getHeaders()->remove('Expires');
    }

    /**
     * Waarom deze respons niet in de cache hoort, of null als hij erin mag.
     */
    private function unfitReason(Response $response): ?string
    {
        if ($response->getStatusCode() !== 200) {
            return 'status';
        }

        $contentType = $response->getContentType();
        if ($contentType !== null && $contentType !== 'text/html') {
            return 'type';
        }

        $content = $response->content;
        if (!is_string($content) || trim($content) === '') {
            return 'empty';
        }

        if ($this->containsCsrfToken($content)) {
            return 'csrf';
        }

        return null;
    }

    /**
     * Een ingevuld CSRF-veld (van csrfInput(), Formie of een andere plugin)
     * hoort bij één bezoeker. Statisch opgeslagen krijgt iedereen daarna een
     * 400 bij het versturen. De lege velden van craft.cachekit.csrfInput()
     * vallen hier niet onder.
     */
    public function containsCsrfToken(string $content): bool
    {
        $name = preg_quote(Craft::$app->getConfig()->getGeneral()->csrfTokenName, '/');
        if (!preg_match_all('/<input\b[^>]*\bname\s*=\s*["\']' . $name . '["\'][^>]*>/i', $content, $inputs)) {
            return false;
        }
        foreach ($inputs[0] as $input) {
            if (preg_match('/\bvalue\s*=\s*["\'][^"\']+["\']/i', $input)) {
                return true;
            }
        }
        return false;
    }

    private function hasPublicQueryString(Request $request): bool
    {
        $params = $request->getQueryParams();
        unset($params[Craft::$app->getConfig()->getGeneral()->pathParam]);
        return $params !== [];
    }
}
