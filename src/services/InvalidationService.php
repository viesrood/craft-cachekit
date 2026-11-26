<?php

declare(strict_types=1);

namespace viesrood\cachekit\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Asset;
use craft\elements\Category;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\helpers\ElementHelper;
use craft\helpers\Queue;
use Throwable;
use viesrood\cachekit\jobs\WarmUrisJob;
use viesrood\cachekit\Plugin;

class InvalidationService
{
    /** Element-types die een regel in elementRules kunnen hebben. */
    public const RULE_TYPES = [
        'globalSet' => 'Globale set',
        'categoryGroup' => 'Categoriegroep',
        'volume' => 'Assetvolume',
    ];

    /** @var array<string, string> */
    private array $oldUris = [];

    /** @var array<int, array<string, bool>> */
    private array $pending = [];

    public static function supports(ElementInterface $element): bool
    {
        return $element instanceof Entry
            || $element instanceof Category
            || $element instanceof GlobalSet
            || $element instanceof Asset;
    }

    public function rememberOldUri(ElementInterface $element): void
    {
        if (!$element->id || !$element->siteId || !($element instanceof Entry || $element instanceof Category)) {
            return;
        }

        $uri = (new Query())
            ->select(['uri'])
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $element->id, 'siteId' => $element->siteId])
            ->scalar();

        if (is_string($uri)) {
            $this->oldUris[$this->key($element)] = $uri;
        }
    }

    /**
     * Cache-invalidatie mag een save nooit laten mislukken; een niet
     * geleegde cache is te repareren, een geblokkeerde redactie niet. In
     * devMode gooien we wel door.
     */
    public function invalidate(ElementInterface $element, bool $deleted = false): void
    {
        try {
            $this->doInvalidate($element, $deleted);
        } catch (Throwable $exception) {
            if (Craft::$app->getConfig()->getGeneral()->devMode) {
                throw $exception;
            }
            Craft::warning(
                "CacheKit kon de cache voor element {$element->id} niet legen: {$exception->getMessage()}",
                'cachekit',
            );
        }
    }

    private function doInvalidate(ElementInterface $element, bool $deleted): void
    {
        if (ElementHelper::isDraftOrRevision($element) || !$element->siteId) {
            return;
        }
        $siteId = (int)$element->siteId;
        $cache = Plugin::getInstance()->getCache();
        if ($cache->isExcludedSite($siteId)) {
            return;
        }

        $rule = $this->ruleFor($element);
        if ($rule === null) {
            return;
        }

        // De eigen pagina gaat altijd direct weg: die kan offline zijn gezet
        // of van URI zijn veranderd, en mag dan geen minuut langer bestaan.
        $refreshSelf = !empty($rule['refreshSelf']);
        $selfUris = [];
        if ($refreshSelf) {
            if (is_string($element->uri) && $element->uri !== '') {
                $selfUris[] = $cache->normalizeTarget($element->uri);
            }
            $oldUri = $this->oldUris[$this->key($element)] ?? null;
            if (is_string($oldUri) && $oldUri !== '') {
                $selfUris[] = $cache->normalizeTarget($oldUri);
            }
            $selfUris = array_values(array_unique($selfUris));
            $cache->deletePatterns($siteId, $selfUris);
        }

        $patterns = array_values(array_diff($cache->parseTargets($rule['uriPatterns'] ?? []), $selfUris));
        $warmUris = $this->collect($siteId, $patterns, Plugin::getInstance()->getSettings()->refreshInPlace);

        if ($refreshSelf && !$deleted && $this->isLive($element) && is_string($element->uri) && $element->uri !== '') {
            $warmUris[] = $cache->normalizeTarget($element->uri);
        }

        $this->schedule($siteId, $warmUris);
    }

    /**
     * Ververs patronen vanuit de utility of de console. Op zijn plek: de
     * huidige versie blijft geserveerd tot de nieuwe klaar is.
     *
     * @return string[] de ingeplande URI's
     */
    public function queuePatterns(int $siteId, array $patterns, bool $inPlace = true): array
    {
        if (Plugin::getInstance()->getCache()->isExcludedSite($siteId)) {
            return [];
        }
        $patterns = Plugin::getInstance()->getCache()->parseTargets($patterns);
        $uris = $this->collect($siteId, $patterns, $inPlace);
        $this->schedule($siteId, $uris);
        return $uris;
    }

    /**
     * Alles opnieuw renderen zonder iets weg te gooien: wat in de cache staat
     * plus elke live entry die cachebaar is. Bedoeld na een deploy of een
     * wijziging die overal doorwerkt.
     *
     * @return int aantal ingeplande URI's
     */
    public function refreshAll(): int
    {
        $cache = Plugin::getInstance()->getCache();
        $count = 0;
        foreach ($cache->sites() as $site) {
            $siteId = (int)$site->id;
            $uris = array_values(array_unique(array_merge(
                $cache->listUris($siteId),
                $this->cacheableEntryUris($siteId),
            )));
            $this->schedule($siteId, $uris);
            $count += count($uris);
        }
        return $count;
    }

    /**
     * Leegt de hele cache en plant meteen het opnieuw opbouwen in van wat erin
     * stond en van alle live entries. Zonder dat tweede deel blijft een site
     * na "alles legen" koud tot elke pagina een eerste bezoeker heeft gehad.
     *
     * @return int aantal ingeplande URI's
     */
    public function clearAllAndRebuild(): int
    {
        $cache = Plugin::getInstance()->getCache();
        $before = [];
        foreach ($cache->sites() as $site) {
            $before[(int)$site->id] = $cache->listUris((int)$site->id);
        }

        $cache->clearAll();

        $count = 0;
        foreach ($cache->sites() as $site) {
            $siteId = (int)$site->id;
            $uris = array_values(array_unique(array_merge(
                $before[$siteId] ?? [],
                $this->cacheableEntryUris($siteId),
            )));
            $this->schedule($siteId, $uris);
            $count += count($uris);
        }
        return $count;
    }

    /**
     * Ververst entries die sinds $since vanzelf live zijn gegaan of verlopen
     * (postDate/expiryDate), alsof ze zijn opgeslagen. Die veranderen zonder
     * save van status, dus geen enkele andere route merkt het op.
     *
     * @return int aantal verwerkte entries
     */
    public function invalidateScheduled(\DateTimeInterface $since, \DateTimeInterface $until): int
    {
        // Craft bewaart datums in UTC.
        $utc = new \DateTimeZone('UTC');
        $from = (new \DateTime('@' . $since->getTimestamp()))->setTimezone($utc)->format('Y-m-d H:i:s');
        $to = (new \DateTime('@' . $until->getTimestamp()))->setTimezone($utc)->format('Y-m-d H:i:s');

        $ids = Entry::find()
            ->site('*')
            ->status(null)
            ->andWhere(['or',
                ['and', ['>=', 'entries.postDate', $from], ['<', 'entries.postDate', $to]],
                ['and', ['>=', 'entries.expiryDate', $from], ['<', 'entries.expiryDate', $to]],
            ])
            ->ids();

        $count = 0;
        foreach (array_unique($ids) as $id) {
            foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
                $entry = Entry::find()->id($id)->siteId($siteId)->status(null)->one();
                if ($entry instanceof Entry) {
                    $this->invalidate($entry);
                    $count++;
                }
            }
        }
        return $count;
    }

    /**
     * Pagina's ouder dan hun maximale leeftijd (maxAgeRules) op hun plek
     * verversen.
     *
     * @return int aantal ingeplande URI's
     */
    public function queueExpired(): int
    {
        $cache = Plugin::getInstance()->getCache();
        if (Plugin::getInstance()->getSettings()->maxAgeRules === []) {
            return 0;
        }

        $count = 0;
        foreach ($cache->sites() as $site) {
            $siteId = (int)$site->id;
            $expired = [];
            foreach ($cache->listUris($siteId) as $uri) {
                $maxAge = $cache->maxAgeFor($uri);
                $age = $maxAge === null ? null : $cache->ageOf($siteId, $uri);
                if ($maxAge !== null && $age !== null && $age >= $maxAge) {
                    $expired[] = $uri;
                }
            }
            $this->schedule($siteId, $expired);
            $count += count($expired);
        }
        return $count;
    }

    /**
     * Draait via onAfterRequest en na elke queuejob, dus buiten elke
     * aanroeper om: hier mag niets meer ontsnappen.
     */
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        try {
            $settings = Plugin::getInstance()->getSettings();
            if (!$settings->warmAfterSave) {
                return;
            }

            // Kleine jobs: één job met honderden URI's overschrijdt de TTR,
            // wordt afgebroken en begint steeds opnieuw.
            $batchSize = max(1, $settings->warmBatchSize);
            foreach ($pending as $siteId => $uris) {
                foreach (array_chunk(array_keys($uris), $batchSize) as $batch) {
                    $batch = array_map('strval', $batch);
                    Queue::push(
                        new WarmUrisJob(['siteId' => (int)$siteId, 'uris' => $batch]),
                        null,
                        null,
                        count($batch) * $settings->warmRequestTimeout + 60,
                    );
                }
            }
        } catch (Throwable $exception) {
            Craft::warning('CacheKit kon het opwarmen niet inplannen: ' . $exception->getMessage(), 'cachekit');
        }
    }

    public function hasPending(): bool
    {
        return $this->pending !== [];
    }

    /**
     * De URI's die bij patronen horen. Op zijn plek: de gecachte URI's die
     * passen plus de exacte patronen, niets verwijderd. Anders: eerst
     * verwijderen, dan dezelfde set opwarmen.
     *
     * @param string[] $patterns
     * @return string[]
     */
    private function collect(int $siteId, array $patterns, bool $inPlace): array
    {
        if ($patterns === []) {
            return [];
        }
        $cache = Plugin::getInstance()->getCache();
        $found = $inPlace ? $cache->matchingUris($siteId, $patterns) : $cache->deletePatterns($siteId, $patterns);
        return array_values(array_unique(array_merge($found, $this->explicitTargets($patterns))));
    }

    /**
     * @return string[]
     */
    private function cacheableEntryUris(int $siteId): array
    {
        $cache = Plugin::getInstance()->getCache();
        $uris = [];
        foreach ($cache->liveEntryUris($siteId) as $uri) {
            if ($cache->isCacheableUri($uri)) {
                $uris[] = $cache->normalizeTarget($uri);
            }
        }
        return $uris;
    }

    /**
     * @param string[] $uris
     */
    private function schedule(int $siteId, array $uris): void
    {
        foreach ($uris as $uri) {
            $this->pending[$siteId][(string)$uri] = true;
        }
    }

    private function isLive(ElementInterface $element): bool
    {
        if (!$element->enabled || !$element->getEnabledForSite()) {
            return false;
        }
        return !$element instanceof Entry || $element->getStatus() === Entry::STATUS_LIVE;
    }

    private function ruleFor(ElementInterface $element): ?array
    {
        $settings = Plugin::getInstance()->getSettings();

        if ($element instanceof Entry) {
            $section = $element->getSection();
            if ($section === null) {
                return null;
            }
            foreach ($settings->sectionRules as $rule) {
                if (is_array($rule) && ($rule['section'] ?? null) === $section->handle) {
                    return $rule;
                }
            }
            return null;
        }

        [$type, $handle] = match (true) {
            $element instanceof GlobalSet => ['globalSet', $element->handle],
            $element instanceof Category => ['categoryGroup', $element->getGroup()->handle],
            $element instanceof Asset => ['volume', $element->getVolume()->handle],
            default => [null, null],
        };
        if ($type === null) {
            return null;
        }

        foreach ($settings->elementRules as $rule) {
            if (!is_array($rule) || ($rule['type'] ?? null) !== $type) {
                continue;
            }
            $ruleHandle = trim((string)($rule['handle'] ?? ''));
            if ($ruleHandle === '*' || $ruleHandle === '' || $ruleHandle === $handle) {
                return $rule;
            }
        }
        return null;
    }

    /**
     * @param string[] $patterns
     * @return string[]
     */
    private function explicitTargets(array $patterns): array
    {
        return array_values(array_filter($patterns, static fn(string $uri): bool => !str_contains($uri, '*')));
    }

    private function key(ElementInterface $element): string
    {
        return $element->id . ':' . $element->siteId;
    }
}
