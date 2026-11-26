<?php

declare(strict_types=1);

namespace viesrood\cachekit\models;

use craft\base\Model;

class Settings extends Model
{
    public bool $cachingEnabled = false;

    public string $cachePath = '$CACHEKIT_CACHE_PATH';

    /** @var string[] */
    public array $includedUriPatterns = [];

    /** @var string[] */
    public array $excludedUriPatterns = [];

    /**
     * @var array<int, array{section?: string, refreshSelf?: bool|string|int, uriPatterns?: string|array}>
     */
    public array $sectionRules = [];

    /**
     * @var string[] Handles van sites die CacheKit volledig met rust laat:
     * geen cache, geen opwarmen, geen verversen, niet in de noodkopie. Bedoeld
     * voor een site die naast de publieke draait maar zelf niet publiek is,
     * zoals een afgeschermde site in opbouw. Zonder deze uitsluiting telt elke
     * loginredirect van zo'n site als mislukte pagina en haalt de noodkopie de
     * foutgrens niet meer.
     */
    public array $excludedSites = [];

    /**
     * @var array<int, array{type?: string, handle?: string, refreshSelf?: bool|string|int, uriPatterns?: string|array}>
     * Verversregels voor andere elementen dan entries: globale sets
     * (type globalSet), categorieën (categoryGroup) en assets (volume). Een
     * handle '*' geldt voor alle sets, groepen of volumes van dat type.
     */
    public array $elementRules = [];

    /**
     * Pagina's die een regel via een patroon raakt, blijven staan tot de
     * nieuwe versie klaar is, in plaats van eerst te worden verwijderd. Zo
     * wordt de site na een save nooit koud. De eigen URI van het opgeslagen
     * element wordt altijd direct verwijderd.
     */
    public bool $refreshInPlace = true;

    /**
     * @var array<int, array{uriPattern?: string, maxAge?: int|string}>
     * Maximale leeftijd in minuten per URI-patroon. De eerste regel die past
     * telt. `cachekit/cache/refresh-expired` ververst wat ouder is.
     */
    public array $maxAgeRules = [];

    public bool $warmAfterSave = true;

    public int $warmRequestTimeout = 30;

    /** Aantal URI's per opwarmjob, zodat een job binnen zijn TTR blijft. */
    public int $warmBatchSize = 25;

    /**
     * Map voor de noodkopie van de site. Moet onder de webroot liggen, want
     * Apache serveert hem rechtstreeks zodra de noodmodus aan staat.
     */
    public string $snapshotPath = '$CACHEKIT_SNAPSHOT_PATH';

    /**
     * Zolang dit bestand bestaat staat de noodmodus aan. Moet buiten de
     * webroot liggen, zodat niemand hem via het web kan zetten of weghalen.
     */
    public string $emergencyFlagPath = '$CACHEKIT_EMERGENCY_FLAG';

    /** @var string[] Routes zonder entry die ook in het snapshot moeten. */
    public array $snapshotExtraUris = ['robots.txt', 'sitemap.xml'];

    /** Volg de sitemaps uit de extra URI's naar sub-sitemaps en pagina's. */
    public bool $snapshotFollowSitemaps = true;

    /**
     * @var string[] Patronen die buiten de live cache vallen maar in de
     * noodmodus wel statisch mogen, zoals een contactpagina.
     */
    public array $snapshotIncludeUriPatterns = [];

    /**
     * @var string[] Padprefixen die in de noodmodus een 503 krijgen. De
     * cpTrigger en actionTrigger van Craft komen er altijd automatisch bij.
     */
    public array $emergencyBlockedPrefixes = ['api'];

    protected function defineRules(): array
    {
        return [
            [['cachePath'], 'required'],
            [['warmRequestTimeout'], 'integer', 'min' => 1, 'max' => 300],
            [['warmBatchSize'], 'integer', 'min' => 1, 'max' => 500],
            [['refreshInPlace'], 'boolean'],
            [['includedUriPatterns', 'excludedUriPatterns', 'sectionRules', 'elementRules', 'maxAgeRules', 'excludedSites'], 'safe'],
            [['snapshotPath', 'emergencyFlagPath'], 'string'],
            [['snapshotExtraUris', 'snapshotIncludeUriPatterns', 'emergencyBlockedPrefixes'], 'safe'],
            [['snapshotFollowSitemaps'], 'boolean'],
        ];
    }
}
