<?php

declare(strict_types=1);

namespace viesrood\cachekit\console\controllers;

use Craft;
use craft\console\Controller;
use Throwable;
use viesrood\cachekit\Plugin;
use yii\console\ExitCode;

class CacheController extends Controller
{
    /** Bij refresh-expired: meld wat er is ingepland. */
    public bool $report = false;

    public function options($actionID): array
    {
        $options = parent::options($actionID);
        if ($actionID === 'refresh-expired') {
            $options[] = 'report';
        }
        return $options;
    }

    public function actionClear(string $targets = '*'): int
    {
        $patterns = Plugin::getInstance()->getCache()->parseTargets($targets);
        $count = 0;
        foreach (Plugin::getInstance()->getCache()->sites() as $site) {
            $count += count(Plugin::getInstance()->getCache()->deletePatterns((int)$site->id, $patterns));
        }
        $this->stdout("$count gecachte pagina('s) verwijderd.\n");
        return ExitCode::OK;
    }

    public function actionRefresh(string $targets = '*'): int
    {
        $patterns = Plugin::getInstance()->getCache()->parseTargets($targets);
        foreach (Plugin::getInstance()->getCache()->sites() as $site) {
            Plugin::getInstance()->getInvalidation()->queuePatterns((int)$site->id, $patterns);
        }
        Plugin::getInstance()->getInvalidation()->flush();
        $this->stdout("Cacheverversing ingepland.\n");
        return ExitCode::OK;
    }

    public function actionWarm(): int
    {
        foreach (Plugin::getInstance()->getCache()->sites() as $site) {
            $uris = [];
            foreach (Plugin::getInstance()->getCache()->liveEntryUris((int)$site->id) as $uri) {
                if (Plugin::getInstance()->getCache()->isCacheableUri($uri)) {
                    $uris[] = $uri;
                }
            }
            Plugin::getInstance()->getInvalidation()->queuePatterns((int)$site->id, $uris);
        }
        Plugin::getInstance()->getInvalidation()->flush();
        $this->stdout("Cacheopwarming ingepland.\n");
        return ExitCode::OK;
    }

    /**
     * Bouwt alles opnieuw op zonder iets weg te gooien: de huidige pagina's
     * blijven geserveerd tot de nieuwe versie klaar is. Bedoeld na een deploy.
     */
    public function actionRefreshAll(): int
    {
        $count = Plugin::getInstance()->getInvalidation()->refreshAll();
        Plugin::getInstance()->getInvalidation()->flush();
        $this->stdout("$count pagina('s) ingepland om opnieuw op te bouwen.\n");
        return ExitCode::OK;
    }

    /**
     * Voor een cron (bijvoorbeeld elke 10 minuten). Ververst pagina's die
     * ouder zijn dan hun maximale leeftijd (maxAgeRules) en entries die sinds
     * de vorige run vanzelf live zijn gegaan of verlopen. Zwijgt bij succes.
     */
    public function actionRefreshExpired(): int
    {
        $invalidation = Plugin::getInstance()->getInvalidation();
        $stateFile = Craft::getAlias('@storage') . '/cachekit/refresh-expired-last-run';

        $now = new \DateTimeImmutable();
        $last = is_file($stateFile) ? (int)trim((string)file_get_contents($stateFile)) : 0;
        // Eerste run, of een onleesbare: één dag terugkijken is ruim genoeg.
        $since = $last > 0 ? (new \DateTimeImmutable())->setTimestamp($last) : $now->modify('-1 day');

        try {
            $scheduled = $invalidation->invalidateScheduled($since, $now);
            $expired = $invalidation->queueExpired();
            $invalidation->flush();
        } catch (Throwable $exception) {
            $this->stderr('CacheKit refresh-expired mislukt: ' . $exception->getMessage() . "\n");
            return ExitCode::UNSPECIFIED_ERROR;
        }

        \craft\helpers\FileHelper::writeToFile($stateFile, (string)$now->getTimestamp());

        if ($this->report) {
            $this->stdout("$scheduled geplande entr(y/ies) en $expired verlopen pagina('s) ingepland.\n");
        }
        return ExitCode::OK;
    }

    public function actionDiagnose(): int
    {
        $cache = Plugin::getInstance()->getCache();
        $path = $cache->getBasePath();
        $webroot = Craft::getAlias('@webroot');
        $this->stdout("Cachepad: $path\n");
        $this->stdout('Binnen @webroot: ' . (str_starts_with($path, rtrim($webroot, '/') . '/') ? 'ja' : 'nee') . "\n");
        $this->stdout('Schrijfbaar: ' . ((is_dir($path) ? is_writable($path) : is_writable(dirname($path))) ? 'ja' : 'nee') . "\n");
        $this->stdout('Pagina’s: ' . $cache->countAll() . "\n");
        $this->stdout('Caching actief: ' . (Plugin::getInstance()->getSettings()->cachingEnabled ? 'ja' : 'nee') . "\n");

        $snapshot = Plugin::getInstance()->getSnapshot();
        try {
            $this->stdout("\nSnapshotpad: {$snapshot->getPath()}\n");
            $this->stdout("Vlagbestand: {$snapshot->getFlagPath()}\n");
        } catch (Throwable $exception) {
            $this->stdout("\nNoodmodus niet ingesteld: {$exception->getMessage()}\n");
            return ExitCode::OK;
        }
        $manifest = $snapshot->getManifest();
        $this->stdout('Snapshot gebouwd: ' . ($manifest['builtAt'] ?? 'nog nooit') . "\n");
        if ($manifest !== null) {
            $this->stdout("Snapshotpagina's: {$manifest['pages']}\n");
        }
        $this->stdout('Noodmodus actief: ' . ($snapshot->isEmergencyActive() ? 'JA' : 'nee') . "\n");
        return ExitCode::OK;
    }
}
