<?php

namespace Drupal\pagedesigner_export\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\TypedData\TranslatableInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\pagedesigner\Entity\Element;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\UserInterface;

/**
 * Exports Pagedesigner element trees to JSON.
 */
class Exporter {

  /**
   * Constructs the Exporter service.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected LanguageManagerInterface $languageManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityTypeBundleInfoInterface $entityTypeBundleInfo,
    protected ConfigFactoryInterface $configFactory,
    protected AliasManagerInterface $aliasManager,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected ?ModuleHandlerInterface $moduleHandler = NULL,
    protected ?MenuLinkManagerInterface $menuLinkManager = NULL,
    protected ?Connection $database = NULL,
    protected ?ThemeHandlerInterface $themeHandler = NULL,
    protected ?PluginManagerInterface $patternManager = NULL,
  ) {}

  /**
   * Export contract schema version.
   */
  // 0.13.0 adds `source.front_page` — the node `system.site page.front` serves
  // at `/`, resolved to `{path, entity_type, entity_id}` — so a consumer knows
  // the front page from configuration rather than from a URL shape (an
  // aliased front page never sits at `/`). Page `paths` are now the URL each
  // language is SERVED under (language prefix included, `/en/homepage`), the
  // same path a link on the site carries; before, a prefixed site exported
  // bare aliases that never matched its own links.
  // 0.12.0 adds `assets` and `customCss` to `theme.json`: the logo and favicon
  // the theme settings point at, the theme's own SVG icons, the `@font-face`
  // rules of its compiled stylesheets with their files, and those stylesheets
  // themselves (inline when small) — what a migration needs to rebuild the
  // visual identity beyond the settings, and what the scalar filter used to
  // drop (`logo.path`). The manifest's `theme` summary says whether they exist.
  // 0.11.0 adds `source.search`: whether Search API is installed, its servers
  // with their backend (Solr, Elasticsearch, database), its indexes and the
  // views built on them. A consumer can then tell a search results block from
  // a content listing by configuration rather than by the view's name, and a
  // target requirements plan can name the backend the target has to provide.
  // 0.10.0 adds `machine_name` and `description` to each vocabulary in
  // `taxonomies.json` / `get_taxonomies`: the vocabulary gate shows a reviewer
  // what a vocabulary is FOR beside its label.
  // 0.9.0 adds `webforms.json` (`content.webforms_file`): every webform's
  // config verbatim plus its submissions, so a page's placed form and an
  // event's lifted registration form can exist on the target. It also adds
  // `description` to `field_definitions` — the field's editor-facing help
  // text, so a reviewer mapping an unfamiliar site's fields reads what a
  // field is FOR and not only what it is called.
  // 0.5.0 adds `field_definitions`: the declared schema of the fields an entity
  // exports, so target setup can create a counterpart field instead of guessing
  // its type from a sample value. Consumers check the MAJOR version only, so
  // older readers keep working.
  // 0.6.0 adds `users.json` (accounts + roles, so a migrated page can keep its
  // author) and `pagedesigner_child_count` per page (so a consumer can tell a
  // real composition from an empty one without fetching its tree).
  // 0.7.0 adds `pagedesigner_content_count`: the same question asked properly,
  // counting the CONTENT elements anywhere under the root rather than the
  // root's direct children, so a page left holding empty rows reads as empty.
  // 0.8.0 adds `theme.json` (and a `theme` summary on the manifest): the
  // site's design as data — `iq_barrio.settings` verbatim, the resolved palette
  // and the per-pattern class / styling-option vocabulary — so a migration can
  // carry the visual identity, not only the content.
  // 0.14.0 adds `source.hosts` — every host the site is known to answer to
  // (the export request's host, literal `trusted_host_patterns`, a sitemap
  // module's configured base URL) — because an export taken on a preview
  // environment carries the preview host in `base_url` while editors link the
  // live domain; a consumer treats every listed host as same-site. It also
  // adds `source_value` to a referenced media entity whose source is not a
  // file (an oEmbed video's URL, a remote embed's code): the media IS that
  // value, and its only file is the generated thumbnail.
  // 0.15.0 exports the elements an element references outside its children
  // tree (every `pagedesigner_element` reference field, not only
  // `field_styles`): a gallery's `field_gallery` → `gallery_gallery` element
  // → `gallery_item` children with their `field_media`. Before, every
  // gallery was exported without its images.
  // 0.18.0 resolves every placed block (`block` on the element, next to
  // `fields`): the block's plugin and settings, and for a views block the
  // display's base entity type and bundles, contextual arguments, exposed
  // and fixed filters (with the terms they are fixed to), sorts and pager.
  // A consumer used to guess all of that from the block id's spelling.
  // 0.16.0 pages the MCP export: `get_migration_manifest` takes `batch_size`
  // and `after_id` and returns one slice of the site's entities (pages and
  // plain entities together) with a `paging` cursor; `get_entities` with
  // `entity_keys` loads only those entities; `get_users` and `get_webforms`
  // page by uid / sid. A web request runs under the PHP memory and time
  // limits, and a site with 20 000 nodes cannot be described in one: the
  // unpaged calls exhausted 256 MB. Unpaged calls answer as before.
  // 0.19.0 adds what a site shows of an author to each account: `first_name`
  // / `last_name` (from the user fields named that way) and `picture` (the
  // account's `user_picture`). A page shows its author by name and portrait,
  // and the account name alone is often just a login or an e-mail address.
  // 0.20.0 adds the taxonomy terms a referenced media entity is tagged with
  // (`referenced_entity.terms`: field, vocabulary, tid, uuid, name). Media libraries
  // are sorted by category; without the terms the target's media arrived
  // untagged.
  // 0.21.0 lets a consumer scope the export before it reads anything:
  // `get_content_inventory` counts the site's entities per bundle (and per
  // domain on a Domain Source site) without loading one, and
  // `get_migration_manifest` takes `bundles` and `domain`. A site that keeps
  // a shop catalogue or user-generated records as nodes next to its pages
  // otherwise has every one of them walked and exported to reach the pages.
  // The paged manifest also leaves unpublished entities to the query now
  // instead of loading them to find nothing exportable.
  public const MIGRATION_SCHEMA_VERSION = '0.21.0';

  /**
   * The field Domain Source keeps an entity's canonical domain in.
   */
  protected const DOMAIN_SOURCE_FIELD = 'field_domain_source';

  /**
   * Entities loaded at once by the unpaged discovery loops.
   *
   * The entity cache is reset after each chunk, so memory stays bounded by
   * the chunk rather than by the site.
   */
  protected const LOAD_CHUNK_SIZE = 100;

  /**
   * The `iq_barrio.settings` keys that hold literal colours.
   *
   * Every other `*_color*` key holds one of these NAMES (`primary`, `grey5`,
   * `white`, …); the theme interpolates `$color-<name>` into its SCSS. The
   * palette is therefore the only place a consumer can turn a name into a hex.
   */
  public const PALETTE_KEYS = [
    'primary', 'secondary', 'tertiary', 'quaternary',
    'grey1', 'grey2', 'grey3', 'grey4', 'grey5',
    'black', 'white',
  ];

  /**
   * Element bundles that hold no content of their own.
   *
   * Structure (`container`, `row`, `cell`, `layout`), the UI-patterns shell
   * (`component` — its payload lives in its `content` children) and the
   * presentation attachments (`style`, `class`, the responsive-image helpers).
   * Everything else counts: `content`, `image`, `svg`, `link`, `document`,
   * `audio`, `video`, `embed`, `gallery`, `block`, `webform`, …
   *
   * A DENY-list on purpose. A bundle a future `pagedesigner_*` sub-module ships
   * counts as content until it is listed here, so an unknown element keeps its
   * page in the reviewer's hands; an allow-list would silently classify that
   * page as empty and skip it.
   */
  public const NON_CONTENT_ELEMENT_TYPES = [
    'container',
    'row',
    'cell',
    'component',
    'layout',
    'style',
    'class',
    'component_sizes',
    'image_style_template',
  ];

  /**
   * Build a migration manifest for source entities with pagedesigner roots.
   *
   * @param array $options
   *   Manifest options:
   *   - entity_type: Entity type ID, defaults to node.
   *   - bundle: Optional bundle filter.
   *   - bundles: Optional list of bundles the export is scoped to.
   *   - domain: Optional Domain Source id; entities assigned to another
   *     domain are left out.
   *   - field: Optional pagedesigner field filter.
   *   - limit: Optional page/root limit.
   *   - include_unpublished: Include unpublished page translations.
   *
   * @return array
   *   The manifest data.
   */
  public function buildMigrationManifest(array $options = []): array {
    $siteConfig = $this->configFactory->get('system.site');
    $entityTypeId = (string) ($options['entity_type'] ?? 'node');

    return [
      'schema_version' => self::MIGRATION_SCHEMA_VERSION,
      'source' => [
        'adapter' => 'pagedesigner_export',
        'site_name' => $siteConfig->get('name') ?: NULL,
        'site_uuid' => $siteConfig->get('uuid') ?: NULL,
        'base_url' => $this->getBaseUrl(),
        'hosts' => $this->siteHosts(),
        'default_langcode' => $this->languageManager->getDefaultLanguage()->getId(),
        'drupal_version' => \Drupal::VERSION,
        'exported_at' => time(),
        'module_version' => self::MIGRATION_SCHEMA_VERSION,
        'search' => $this->searchSummary(),
        'front_page' => $this->frontPageSummary(),
      ],
      'pages' => $this->discoverMigrationPages($entityTypeId, $options),
      'theme' => $this->themeSummary(),
    ];
  }

  /**
   * Export a complete migration package with manifest.json and pages/*.json.
   *
   * @param string $outputDirectory
   *   Output package directory.
   * @param array $options
   *   Export options. See buildMigrationManifest().
   *
   * @return array
   *   Export result with manifest data and page count.
   *
   * @throws \Exception
   *   If any tree cannot be exported or written.
   */
  public function exportMigrationPackage(string $outputDirectory, array $options = []): array {
    $manifest = $this->buildMigrationManifest($options);
    $sanitizeLocalUrls = (bool) ($options['sanitize_local_urls'] ?? TRUE);

    $pagesDirectory = rtrim($outputDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'pages';
    if (!is_dir($pagesDirectory) && !mkdir($pagesDirectory, 0775, TRUE) && !is_dir($pagesDirectory)) {
      throw new \Exception("Failed to create pages directory: {$pagesDirectory}");
    }

    foreach ($manifest['pages'] as &$page) {
      $tree = $this->export((int) $page['pagedesigner_root_id'], $page['default_langcode'], $sanitizeLocalUrls);
      $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . $page['export_file'], $tree);
      // Stable per-page hash so re-exports can skip unchanged pages.
      $page['content_hash'] = sha1(json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }
    unset($page);

    // Step-3 content (schema 0.3.0): taxonomy trees, menus, and entities
    // without pagedesigner roots — compositions reference them, so they
    // must exist on the target first.
    $taxonomies = $this->exportTaxonomies();
    $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . 'taxonomies.json', $taxonomies);
    $menus = $this->exportMenus();
    $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . 'menus.json', $menus);
    // Accounts and roles (schema 0.6.0): a page's owner travels as {uid, name},
    // which the target cannot resolve on its own — it matches by e-mail.
    $users = $this->exportUsers();
    $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . 'users.json', $users);
    // The design (schema 0.8.0): theme settings, palette and the pattern
    // vocabulary that gives the class tokens in the trees their meaning.
    $theme = $this->exportTheme();
    $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . 'theme.json', $theme);
    // Webforms (schema 0.9.0): config verbatim plus submissions. A page places
    // a form by id only, and a child entity names its registration form by id;
    // without this sidecar neither can exist on the target.
    $webforms = $this->exportWebforms();
    $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . 'webforms.json', $webforms);

    $pd_entity_ids = [];
    foreach ($manifest['pages'] as $page) {
      $pd_entity_ids[(string) ($page['entity_type'] ?? 'node') . ':' . (string) ($page['entity_id'] ?? '')] = TRUE;
    }
    $entities = $this->discoverPlainEntities($options, $pd_entity_ids);
    foreach ($entities as &$entity_entry) {
      $payload = $this->exportPlainEntity($entity_entry, $sanitizeLocalUrls);
      $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . $entity_entry['export_file'], $payload);
      $entity_entry['content_hash'] = sha1(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }
    unset($entity_entry);

    $manifest['content'] = [
      'taxonomies_file' => 'taxonomies.json',
      'vocabulary_count' => count($taxonomies['vocabularies'] ?? []),
      'menus_file' => 'menus.json',
      'menu_count' => count($menus['menus'] ?? []),
      'users_file' => 'users.json',
      'user_count' => count($users['users'] ?? []),
      'role_count' => count($users['roles'] ?? []),
      'theme_file' => 'theme.json',
      'webforms_file' => 'webforms.json',
      'webform_count' => count($webforms['webforms'] ?? []),
      'webform_submission_count' => array_sum(array_map(
        static fn (array $webform): int => (int) ($webform['submissionCount'] ?? 0),
        $webforms['webforms'] ?? [],
      )),
      'entities' => $entities,
    ];
    $this->writeJsonFile($outputDirectory . DIRECTORY_SEPARATOR . 'manifest.json', $manifest);

    return [
      'manifest' => $manifest,
      'page_count' => count($manifest['pages']),
      'entity_count' => count($entities),
    ];
  }

  /**
   * Export the site's design as data.
   *
   * Three layers, all read-only:
   * - `theme`: the default theme and its base chain, and which config object
   *   carries the design settings.
   * - `settings`: `iq_barrio.settings` verbatim (strings, as the theme-settings
   *   form saved them). The theme bakes these into compiled CSS at save time,
   *   so the config is the only machine-readable copy of the design.
   * - `palette`: the literal colours, keyed by the NAME the other settings use.
   * - `patterns`: per UI pattern, the toggleable `classes` and the
   *   `styling_options` selects. Without this a consumer sees a tree's
   *   `field_classes` as opaque strings and cannot tell a variant (`inverted`)
   *   from a breakpoint flag (`fullwidth-small`) or a colour pick.
   *
   * A site without iq_barrio (or without UI Patterns) still answers: the
   * layers it lacks are empty, never an error, so the migration proceeds
   * without a design profile instead of failing on it.
   */
  public function exportTheme(): array {
    $chain = $this->themeChain();
    $settingsConfig = in_array('iq_barrio', $chain, TRUE) || $chain === []
      ? 'iq_barrio.settings'
      : $chain[0] . '.settings';
    $settings = $this->configFactory->get($settingsConfig)->get() ?: [];
    if ($settings === [] && $settingsConfig !== 'iq_barrio.settings') {
      $settingsConfig = 'iq_barrio.settings';
      $settings = $this->configFactory->get($settingsConfig)->get() ?: [];
    }
    // Only scalars travel: nested Barrio region/feature arrays are layout
    // chrome, not design, and they bloat the payload.
    $settings = array_filter($settings, static fn ($value): bool => is_scalar($value) || $value === NULL);

    $custom_css = $this->themeStylesheets($chain[0] ?? '');
    return [
      'theme' => [
        'name' => $chain[0] ?? NULL,
        'baseTheme' => $chain[1] ?? NULL,
        'chain' => $chain,
        'settingsConfig' => $settingsConfig,
      ],
      'settings' => $settings,
      'palette' => $this->paletteFromSettings($settings),
      'patterns' => $this->exportPatternVocabulary(),
      'assets' => $this->themeAssets($chain[0] ?? '', $custom_css),
      'customCss' => $custom_css,
    ];
  }

  /**
   * The design's files: logo, favicon, the theme's own icons, the font faces.
   *
   * `logo` / `favicon` come from the default theme's settings (`theme_get_setting`
   * resolves `use_default`, the theme's `logo.svg` fallback and the file URI);
   * `icons` are the SVGs under the theme's `resources/img/` and `patterns/`;
   * `fonts` are the `@font-face` rules found in the theme's stylesheets
   * (`$stylesheets`, see themeStylesheets()) plus the Google/Adobe font
   * stylesheets its libraries link. Every URL is absolute. Empty lists when
   * the theme has nothing, never an error.
   */
  protected function themeAssets(string $theme, array $stylesheets): array {
    $assets = ['logo' => NULL, 'favicon' => NULL, 'icons' => [], 'fonts' => []];
    if ($theme === '') {
      return $assets;
    }
    foreach (['logo', 'favicon'] as $key) {
      try {
        $url = (string) (theme_get_setting($key . '.url', $theme) ?? '');
        $path = (string) (theme_get_setting($key . '.path', $theme) ?? '');
        $use_default = (bool) theme_get_setting($key . '.use_default', $theme);
      }
      catch (\Throwable) {
        continue;
      }
      if ($url === '' && $path === '') {
        continue;
      }
      $assets[$key] = [
        'url' => $this->absoluteUrl($url !== '' ? $url : $path),
        'path' => $path,
        'useDefault' => $use_default,
      ];
    }
    $theme_path = $this->themePath($theme);
    if ($theme_path !== '') {
      $root = rtrim(DRUPAL_ROOT, '/');
      foreach (['resources/img', 'resources/images', 'images', 'img', 'patterns'] as $dir) {
        $absolute = $root . '/' . $theme_path . '/' . $dir;
        if (!is_dir($absolute)) {
          continue;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
          if (strtolower($file->getExtension()) !== 'svg' || count($assets['icons']) >= 200) {
            continue;
          }
          $relative = $theme_path . '/' . $dir . '/' . str_replace($absolute . '/', '', $file->getPathname());
          $relative = str_replace('\\', '/', $relative);
          $assets['icons'][] = [
            'name' => $file->getBasename('.svg'),
            'path' => $relative,
            'url' => $this->absoluteUrl('/' . $relative),
            'bytes' => (int) $file->getSize(),
          ];
        }
      }
    }
    foreach ($stylesheets as $sheet) {
      $content = $sheet['content'] ?? NULL;
      if ($content === NULL && !empty($sheet['path'])) {
        $content = @file_get_contents(rtrim(DRUPAL_ROOT, '/') . '/' . $sheet['path']) ?: '';
      }
      foreach ($this->fontFacesIn((string) $content, (string) ($sheet['path'] ?? '')) as $face) {
        $assets['fonts'][] = $face;
      }
    }
    foreach ($this->externalFontStylesheets($theme) as $url) {
      $assets['fonts'][] = [
        'family' => $this->fontFamilyFromUrl($url),
        'weight' => NULL,
        'style' => NULL,
        'src' => [$url],
        'source' => str_contains($url, 'typekit') ? 'adobe-fonts' : 'google',
      ];
    }
    return $assets;
  }

  /**
   * The compiled stylesheets of the default theme's own libraries.
   *
   * Each `{library, path, url, bytes, content?}`; `content` is inlined below
   * 256 KiB so a consumer can scan hover rules, shadows and transitions
   * without fetching. Base themes' sheets are not included: their look is in
   * the settings; the default theme's sheet is what overrides them.
   */
  protected function themeStylesheets(string $theme): array {
    if ($theme === '' || !\Drupal::hasService('library.discovery')) {
      return [];
    }
    try {
      $libraries = \Drupal::service('library.discovery')->getLibrariesByExtension($theme);
    }
    catch (\Throwable) {
      return [];
    }
    $sheets = [];
    $root = rtrim(DRUPAL_ROOT, '/');
    foreach ((array) $libraries as $library_name => $library) {
      foreach ((array) ($library['css'] ?? []) as $css) {
        if (($css['type'] ?? 'file') !== 'file' || empty($css['data'])) {
          continue;
        }
        $path = ltrim((string) $css['data'], '/');
        $absolute = $root . '/' . $path;
        if (!is_file($absolute)) {
          continue;
        }
        $bytes = (int) filesize($absolute);
        $entry = [
          'library' => $theme . '/' . $library_name,
          'path' => $path,
          'url' => $this->absoluteUrl('/' . $path),
          'bytes' => $bytes,
        ];
        if ($bytes <= 262144) {
          $entry['content'] = (string) @file_get_contents($absolute);
        }
        $sheets[] = $entry;
      }
    }
    return $sheets;
  }

  /**
   * External font stylesheets (Google Fonts, Adobe Fonts) the theme's
   * libraries link.
   */
  protected function externalFontStylesheets(string $theme): array {
    if (!\Drupal::hasService('library.discovery')) {
      return [];
    }
    try {
      $libraries = \Drupal::service('library.discovery')->getLibrariesByExtension($theme);
    }
    catch (\Throwable) {
      return [];
    }
    $urls = [];
    foreach ((array) $libraries as $library) {
      foreach ((array) ($library['css'] ?? []) as $css) {
        $data = (string) ($css['data'] ?? '');
        if (($css['type'] ?? '') === 'external' && preg_match('#fonts\.googleapis\.com|use\.typekit\.net|fonts\.bunny\.net#', $data)) {
          $urls[] = $data;
        }
      }
    }
    return array_values(array_unique($urls));
  }

  /**
   * `@font-face` rules of a stylesheet: family, weight, style, absolute src URLs.
   */
  protected function fontFacesIn(string $css, string $css_path): array {
    $faces = [];
    if ($css === '' || !preg_match_all('/@font-face\s*\{([^}]*)\}/i', $css, $blocks)) {
      return $faces;
    }
    $base_dir = $css_path !== '' ? dirname($css_path) : '';
    foreach ($blocks[1] as $block) {
      $face = ['family' => '', 'weight' => '400', 'style' => 'normal', 'src' => [], 'source' => 'self-hosted'];
      if (preg_match('/font-family\s*:\s*([^;]+);/i', $block, $m)) {
        $face['family'] = trim($m[1], " \t\n\r\0\x0B'\"");
      }
      if (preg_match('/font-weight\s*:\s*([^;]+);/i', $block, $m)) {
        $face['weight'] = trim($m[1]);
      }
      if (preg_match('/font-style\s*:\s*([^;]+);/i', $block, $m)) {
        $face['style'] = trim($m[1]);
      }
      if (preg_match_all('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $block, $urls)) {
        foreach ($urls[2] as $url) {
          if (str_starts_with($url, 'data:')) {
            continue;
          }
          $url = preg_replace('/[?#].*$/', '', $url);
          if (preg_match('#^(https?:)?//#', $url)) {
            $face['src'][] = $url;
          }
          elseif (str_starts_with($url, '/')) {
            $face['src'][] = $this->absoluteUrl($url);
          }
          else {
            $joined = $this->normalizePath(($base_dir !== '' ? $base_dir . '/' : '') . $url);
            $face['src'][] = $this->absoluteUrl('/' . $joined);
          }
        }
      }
      if ($face['family'] !== '') {
        $faces[] = $face;
      }
    }
    return $faces;
  }

  /**
   * The first `family=` of a Google Fonts URL, for the assets list.
   */
  protected function fontFamilyFromUrl(string $url): string {
    if (preg_match('/family=([^&:]+)/', $url, $m)) {
      return str_replace('+', ' ', urldecode($m[1]));
    }
    return '';
  }

  /**
   * The default theme's path relative to DRUPAL_ROOT, '' when unknown.
   */
  protected function themePath(string $theme): string {
    $handler = $this->themeHandler ?? (\Drupal::hasService('theme_handler') ? \Drupal::service('theme_handler') : NULL);
    if ($handler === NULL) {
      return '';
    }
    $info = $handler->listInfo();
    if (!isset($info[$theme]) || !method_exists($info[$theme], 'getPath')) {
      return '';
    }
    return trim((string) $info[$theme]->getPath(), '/');
  }

  /**
   * `a/b/../c` → `a/c`.
   */
  protected function normalizePath(string $path): string {
    $parts = [];
    foreach (explode('/', $path) as $part) {
      if ($part === '' || $part === '.') {
        continue;
      }
      if ($part === '..') {
        array_pop($parts);
        continue;
      }
      $parts[] = $part;
    }
    return implode('/', $parts);
  }

  /**
   * An absolute URL for a stream URI, a root-relative path or an already
   * absolute URL.
   */
  protected function absoluteUrl(string $value): string {
    if ($value === '' || preg_match('#^(https?:)?//#', $value)) {
      return $value;
    }
    if (str_contains($value, '://')) {
      try {
        return $this->fileUrlGenerator->generateAbsoluteString($value);
      }
      catch (\Throwable) {
        return $value;
      }
    }
    try {
      $host = \Drupal::request()->getSchemeAndHttpHost();
    }
    catch (\Throwable) {
      $host = '';
    }
    return $host . '/' . ltrim($value, '/');
  }

  /**
   * The manifest's one-line view of the design: enough to know it is there.
   */
  protected function themeSummary(): array {
    $chain = $this->themeChain();
    $settings = $this->configFactory->get('iq_barrio.settings')->get() ?: [];
    $stylesheets = $this->themeStylesheets($chain[0] ?? '');
    $assets = $this->themeAssets($chain[0] ?? '', $stylesheets);
    return [
      'name' => $chain[0] ?? NULL,
      'baseTheme' => $chain[1] ?? NULL,
      'palette' => $this->paletteFromSettings($settings),
      'hasLogo' => !empty($assets['logo']),
      'hasFavicon' => !empty($assets['favicon']),
      'iconCount' => count($assets['icons']),
      'fontFaceCount' => count($assets['fonts']),
      'customCssBytes' => array_sum(array_map(static fn (array $s): int => (int) ($s['bytes'] ?? 0), $stylesheets)),
    ];
  }

  /**
   * Default theme first, then each base theme in order.
   */
  protected function themeChain(): array {
    $handler = $this->themeHandler ?? (\Drupal::hasService('theme_handler') ? \Drupal::service('theme_handler') : NULL);
    if ($handler === NULL) {
      return [];
    }
    $info = $handler->listInfo();
    $chain = [];
    $name = $handler->getDefault();
    while ($name && isset($info[$name]) && !in_array($name, $chain, TRUE)) {
      $chain[] = $name;
      $name = $info[$name]->base_theme ?? NULL;
    }
    return $chain;
  }

  /**
   * `{name: "#rrggbb"}` for every palette key that holds a colour.
   */
  protected function paletteFromSettings(array $settings): array {
    $palette = [];
    foreach (self::PALETTE_KEYS as $name) {
      $raw = trim((string) ($settings['color_' . $name] ?? ''));
      if ($raw === '') {
        continue;
      }
      if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $raw, $m)) {
        $hex = strtolower($m[1]);
        if (strlen($hex) === 3) {
          $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $palette[$name] = '#' . $hex;
      }
      else {
        // rgb()/named colours are legal CSS; pass them through untouched.
        $palette[$name] = $raw;
      }
    }
    return $palette;
  }

  /**
   * Per Pagedesigner pattern: toggleable classes and styling-option selects.
   *
   * Reads the same `additional` keys the Pagedesigner editor reads
   * (`PatternResource`), minus translation: `classes[key] = {label,
   * description, responsive}` and `stylingOptions[key] = {label, options:
   * {classValue: label}}`. `responsive: true` means the editor stores the
   * class as `<key>-<large|medium|small>`.
   */
  protected function exportPatternVocabulary(): array {
    $manager = $this->patternManager
      ?? (\Drupal::hasService('plugin.manager.ui_patterns') ? \Drupal::service('plugin.manager.ui_patterns') : NULL);
    if ($manager === NULL) {
      return [];
    }
    $patterns = [];
    foreach ($manager->getDefinitions() as $id => $definition) {
      $additional = is_object($definition) && method_exists($definition, 'getAdditional')
        ? (array) $definition->getAdditional()
        : (array) $definition;
      if (empty($additional['pagedesigner'])) {
        continue;
      }
      $classes = [];
      foreach ((array) ($additional['classes'] ?? []) as $key => $class) {
        $class = is_array($class) ? $class : [];
        $classes[(string) $key] = [
          'label' => (string) ($class['label'] ?? $key),
          'description' => (string) ($class['description'] ?? ''),
          'responsive' => !empty($class['responsive']),
        ];
      }
      $stylingOptions = [];
      foreach ((array) ($additional['styling_options'] ?? []) as $key => $option) {
        $option = is_array($option) ? $option : [];
        $values = [];
        foreach ((array) ($option['options'] ?? []) as $classValue => $label) {
          $values[(string) $classValue] = (string) $label;
        }
        $stylingOptions[(string) $key] = [
          'label' => (string) ($option['label'] ?? $key),
          'options' => $values,
        ];
      }
      $patterns[(string) $id] = [
        'type' => (string) ($additional['type'] ?? ''),
        'styles' => !empty($additional['styles']),
        'classes' => $classes,
        'stylingOptions' => $stylingOptions,
      ];
    }
    ksort($patterns);
    return $patterns;
  }

  /**
   * Export every vocabulary with its full term tree and translations.
   */
  public function exportTaxonomies(): array {
    $vocabularies = [];
    if (!$this->entityTypeManager->hasDefinition('taxonomy_term')) {
      return ['vocabularies' => []];
    }
    $vocabulary_storage = $this->entityTypeManager->getStorage('taxonomy_vocabulary');
    $term_storage = $this->entityTypeManager->getStorage('taxonomy_term');

    foreach ($vocabulary_storage->loadMultiple() as $vocabulary) {
      $terms = [];
      foreach ($term_storage->loadTree($vocabulary->id(), 0, NULL, TRUE) as $term) {
        /** @var \Drupal\taxonomy\TermInterface $term */
        $labels = [];
        foreach ($term->getTranslationLanguages() as $langcode => $language) {
          $labels[$langcode] = $term->getTranslation($langcode)->label();
        }
        $parents = $term_storage->loadParents($term->id());
        $parent = $parents ? (int) reset($parents)->id() : 0;
        $terms[] = [
          'tid' => (int) $term->id(),
          'uuid' => $term->uuid(),
          'name' => $term->label(),
          'labels' => $labels,
          'description' => (string) ($term->getDescription() ?? ''),
          'parent' => $parent,
          'weight' => (int) $term->getWeight(),
        ];
      }
      $vocabularies[] = [
        'vid' => $vocabulary->id(),
        'machine_name' => $vocabulary->id(),
        'label' => $vocabulary->label(),
        // What the vocabulary is FOR, as its editors see it: the mapping gate
        // shows it beside the label so a reviewer matching an unfamiliar
        // site's vocabularies has more than a machine name to go on.
        'description' => trim(strip_tags((string) ($vocabulary->getDescription() ?? ''))),
        'terms' => $terms,
      ];
    }

    return ['vocabularies' => $vocabularies];
  }

  /**
   * Export the accounts that own content, plus the site's roles.
   *
   * Per-node owners travel as `{uid, name}` on the page metadata: enough to
   * say WHO wrote a page, not enough to recreate the account on the target,
   * which matches an owner by e-mail. This is the list those uids resolve
   * against.
   *
   * The anonymous user is skipped (uid 0 owns nothing worth migrating) and the
   * implicit `authenticated` role is dropped from both lists — every account
   * has it, so it is never a mapping decision.
   *
   * @param int $afterUid
   *   Paged form (schema 0.16.0): only accounts with a uid above this.
   * @param int|null $limit
   *   Paged form: at most this many accounts, and a `paging` cursor
   *   `{after_uid, next_after_uid, total}` in the result (`next_after_uid`
   *   NULL on the last page). NULL exports every account, unpaged.
   */
  public function exportUsers(int $afterUid = 0, ?int $limit = NULL): array {
    if (!$this->entityTypeManager->hasDefinition('user')) {
      return ['users' => [], 'roles' => []] + ($limit !== NULL
        ? ['paging' => ['after_uid' => $afterUid, 'next_after_uid' => NULL, 'total' => 0]]
        : []);
    }

    $roles = [];
    if ($this->entityTypeManager->hasDefinition('user_role')) {
      foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role) {
        if (in_array($role->id(), ['anonymous', 'authenticated'], TRUE)) {
          continue;
        }
        $roles[] = ['id' => $role->id(), 'label' => (string) $role->label()];
      }
    }

    $users = [];
    $user_storage = $this->entityTypeManager->getStorage('user');
    $query = $user_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', max(0, $afterUid), '>')
      ->sort('uid');
    if ($limit !== NULL) {
      $query->range(0, max(1, $limit));
    }
    $uids = array_values($query->execute());
    foreach (array_chunk($uids, self::LOAD_CHUNK_SIZE * 5) as $chunk) {
      foreach ($user_storage->loadMultiple($chunk) as $account) {
        /** @var \Drupal\user\UserInterface $account */
        $users[] = [
          'uid' => (int) $account->id(),
          'uuid' => $account->uuid(),
          'name' => $account->getAccountName(),
          'mail' => (string) ($account->getEmail() ?? ''),
          'status' => (bool) $account->isActive(),
          'roles' => array_values(array_diff($account->getRoles(), ['authenticated'])),
          'created' => (int) $account->getCreatedTime(),
        ] + $this->userProfile($account);
      }
      $user_storage->resetCache($chunk);
    }

    $result = ['users' => $users, 'roles' => $roles];
    if ($limit !== NULL) {
      $result['paging'] = [
        'after_uid' => $afterUid,
        'next_after_uid' => count($uids) >= max(1, $limit) && $uids ? (int) end($uids) : NULL,
        'total' => (int) $user_storage->getQuery()->accessCheck(FALSE)->condition('uid', 0, '>')->count()->execute(),
      ];
    }
    return $result;
  }

  /**
   * What a site shows of an author: a name in two parts and a portrait.
   *
   * Field names differ per site (`field_first_name`, `field_user_firstname`),
   * so the two name parts are found by how the field name ends. The portrait
   * is core's `user_picture`. Keys are left out when the account has no value.
   */
  protected function userProfile(UserInterface $account): array {
    $profile = [];
    foreach ($account->getFieldDefinitions() as $field_name => $definition) {
      if (!in_array($definition->getType(), ['string', 'text'], TRUE)) {
        continue;
      }
      $key = match (1) {
        preg_match('/(^|_)first_?name$/', $field_name) => 'first_name',
        preg_match('/(^|_)last_?name$/', $field_name) => 'last_name',
        default => NULL,
      };
      $value = $key ? trim((string) $account->get($field_name)->value) : '';
      if ($key && $value !== '' && !isset($profile[$key])) {
        $profile[$key] = $value;
      }
    }
    if ($account->hasField('user_picture') && !$account->get('user_picture')->isEmpty()) {
      $file = $account->get('user_picture')->entity;
      if ($file && $file->getFileUri()) {
        $profile['picture'] = [
          'url' => $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri()),
          'filename' => (string) $file->getFilename(),
          'mime_type' => (string) $file->getMimeType(),
          'alt' => (string) ($account->get('user_picture')->alt ?? ''),
        ];
      }
    }
    return $profile;
  }

  /**
   * Export every webform with its config verbatim and its submissions.
   *
   * A webform is a config entity: elements (a YAML string), settings,
   * handlers, access, third-party settings. The target recreates it from that
   * array as-is — handlers included, recipient addresses and all — so nothing
   * here is normalised. Config translations travel per language when the site
   * has them. Submissions carry their data, timestamps, IP, draft state and
   * the submitter as `uid` plus the account's e-mail (`mail`), which is what
   * the target re-links the submitter by; the source entity a submission was
   * made on (`entity_type`/`entity_id`) is exported for the record only — a
   * source nid means nothing on the target.
   *
   * Example and template forms the webform module ships are skipped, as the
   * Pagedesigner handler skips them. A site without the webform module answers
   * `['webforms' => []]`, never an error.
   *
   * @param bool $withSubmissions
   *   Whether to include submissions (the count is exported either way).
   * @param string|null $webformId
   *   Paged form (schema 0.16.0): only this webform.
   * @param int $afterSid
   *   Paged form: only submissions with a sid above this.
   * @param int|null $limit
   *   Paged form: at most this many submissions per webform, and a `paging`
   *   cursor `{webform_id, after_sid, next_after_sid}` in the result
   *   (`next_after_sid` NULL on the last page, and whenever no single webform
   *   was asked for). NULL exports everything, unpaged.
   *
   * @return array
   *   `{webforms: [{id, uuid, label, status, langcode, config, configTranslations,
   *   submissionCount, submissions}]}`.
   */
  public function exportWebforms(bool $withSubmissions = TRUE, ?string $webformId = NULL, int $afterSid = 0, ?int $limit = NULL): array {
    $paging = $limit !== NULL
      ? ['paging' => ['webform_id' => $webformId, 'after_sid' => $afterSid, 'next_after_sid' => NULL]]
      : [];
    if (!$this->entityTypeManager->hasDefinition('webform')) {
      return ['webforms' => []] + $paging;
    }
    $webform_storage = $this->entityTypeManager->getStorage('webform');
    $submission_storage = $this->entityTypeManager->hasDefinition('webform_submission')
      ? $this->entityTypeManager->getStorage('webform_submission')
      : NULL;
    $user_storage = $this->entityTypeManager->hasDefinition('user')
      ? $this->entityTypeManager->getStorage('user')
      : NULL;
    $languages = array_keys($this->languageManager->getLanguages());
    $default_langcode = $this->languageManager->getDefaultLanguage()->getId();
    $mail_by_uid = [];

    $webforms = [];
    $loaded = $webformId !== NULL && $webformId !== ''
      ? $webform_storage->loadMultiple([$webformId])
      : $webform_storage->loadMultiple();
    foreach ($loaded as $webform_id => $webform) {
      $webform_id = (string) $webform_id;
      if (str_starts_with($webform_id, 'example_') || str_starts_with($webform_id, 'template_')) {
        continue;
      }
      $config_name = 'webform.webform.' . $webform_id;
      $config = $this->configFactory->get($config_name)->getRawData();
      unset($config['_core']);

      $translations = [];
      if ($this->languageManager instanceof ConfigurableLanguageManagerInterface) {
        foreach ($languages as $langcode) {
          if ($langcode === $default_langcode) {
            continue;
          }
          $override = $this->languageManager->getLanguageConfigOverride($langcode, $config_name)->get();
          if (!empty($override)) {
            $translations[$langcode] = $override;
          }
        }
      }

      $submission_ids = [];
      $submission_count = 0;
      if ($submission_storage !== NULL) {
        $submission_count = (int) $submission_storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('webform_id', $webform_id)
          ->count()
          ->execute();
      }
      if ($submission_storage !== NULL && $withSubmissions && $submission_count) {
        $query = $submission_storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('webform_id', $webform_id)
          ->condition('sid', max(0, $afterSid), '>')
          ->sort('sid');
        if ($limit !== NULL) {
          $query->range(0, max(1, $limit));
        }
        $submission_ids = array_values($query->execute());
        if ($limit !== NULL && $webformId !== NULL && count($submission_ids) >= max(1, $limit)) {
          $paging['paging']['next_after_sid'] = (int) end($submission_ids);
        }
      }
      $submissions = [];
      if ($submission_ids) {
        foreach (array_chunk(array_values($submission_ids), 200) as $chunk) {
          foreach ($submission_storage->loadMultiple($chunk) as $submission) {
            /** @var \Drupal\webform\WebformSubmissionInterface $submission */
            $uid = (int) $submission->getOwnerId();
            if ($uid > 0 && !array_key_exists($uid, $mail_by_uid)) {
              $account = $user_storage?->load($uid);
              $mail_by_uid[$uid] = $account ? (string) ($account->getEmail() ?? '') : '';
            }
            $source_entity = $submission->getSourceEntity();
            $submissions[] = [
              'sid' => (int) $submission->id(),
              'uuid' => $submission->uuid(),
              'created' => (int) $submission->getCreatedTime(),
              'completed' => (int) $submission->getCompletedTime(),
              'changed' => (int) $submission->getChangedTime(),
              'in_draft' => (bool) $submission->isDraft(),
              'langcode' => $submission->language()->getId(),
              'remote_addr' => (string) $submission->getRemoteAddr(),
              'uid' => $uid,
              'mail' => $uid > 0 ? ($mail_by_uid[$uid] ?? '') : '',
              'entity_type' => $source_entity ? $source_entity->getEntityTypeId() : NULL,
              'entity_id' => $source_entity ? (string) $source_entity->id() : NULL,
              'sticky' => (bool) $submission->isSticky(),
              'locked' => (bool) $submission->isLocked(),
              'notes' => (string) $submission->getNotes(),
              'data' => $submission->getData(),
            ];
          }
          $submission_storage->resetCache($chunk);
        }
      }

      $webforms[] = [
        'id' => $webform_id,
        'uuid' => $webform->uuid(),
        'label' => (string) $webform->label(),
        'status' => $webform->status(),
        'langcode' => (string) ($config['langcode'] ?? $default_langcode),
        'config' => $config,
        'configTranslations' => $translations,
        'submissionCount' => $submission_count,
        'submissions' => $submissions,
      ];
    }

    return ['webforms' => $webforms] + $paging;
  }

  /**
   * Export custom menus with their menu_link_content trees.
   */
  public function exportMenus(): array {
    $menus = [];
    if (!$this->entityTypeManager->hasDefinition('menu_link_content')) {
      return ['menus' => []];
    }
    $menu_storage = $this->entityTypeManager->getStorage('menu');
    $link_storage = $this->entityTypeManager->getStorage('menu_link_content');

    foreach ($menu_storage->loadMultiple() as $menu) {
      $link_ids = $link_storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('menu_name', $menu->id())
        ->sort('weight', 'ASC')
        ->execute();
      if (!$link_ids) {
        continue;
      }
      $links = [];
      foreach ($link_storage->loadMultiple($link_ids) as $link) {
        /** @var \Drupal\menu_link_content\MenuLinkContentInterface $link */
        $titles = [];
        foreach ($link->getTranslationLanguages() as $langcode => $language) {
          $titles[$langcode] = $link->getTranslation($langcode)->getTitle();
        }
        $links[] = [
          'uuid' => $link->uuid(),
          'title' => $link->getTitle(),
          'titles' => $titles,
          'uri' => $link->link->uri ?? '',
          'parent' => (string) $link->getParentId(),
          'weight' => (int) $link->getWeight(),
          'enabled' => $link->isEnabled(),
          'expanded' => $link->isExpanded(),
          'langcode' => $link->language()->getId(),
        ];
      }
      $menus[] = [
        'id' => $menu->id(),
        'label' => $menu->label(),
        'links' => $links,
      ];
    }

    return ['menus' => $menus];
  }

  /**
   * Discover content entities without pagedesigner roots.
   *
   * @param array $options
   *   Export options (entity_type, bundle filters apply here too).
   * @param array $pd_entity_ids
   *   Map of "entity_type:id" already exported as pagedesigner pages.
   *
   * @return array
   *   Manifest entity entries (without content_hash yet).
   */
  public function discoverPlainEntities(array $options, array $pd_entity_ids): array {
    $entityTypeId = (string) ($options['entity_type'] ?? 'node');
    $entityType = $this->entityTypeManager->getDefinition($entityTypeId, FALSE);
    if (!$entityType || !$entityType->entityClassImplements(ContentEntityInterface::class)) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $idKey = $entityType->getKey('id') ?: 'id';
    $includeUnpublished = (bool) ($options['include_unpublished'] ?? FALSE);
    $limit = isset($options['entity_limit']) && $options['entity_limit'] !== NULL && $options['entity_limit'] !== ''
      ? (int) $options['entity_limit']
      : NULL;

    $query = $storage->getQuery()->accessCheck(FALSE)->sort($idKey, 'ASC');
    $this->applyBundleScope($query, $entityType, $options);
    $this->applyDomainScope($query, $entityTypeId, $options);
    $ids = $query->execute();
    $entries = [];
    $pd_fields_by_bundle = [];
    foreach (array_chunk(array_values($ids), self::LOAD_CHUNK_SIZE) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $entity) {
        $key = $entityTypeId . ':' . $entity->id();
        if (isset($pd_entity_ids[$key])) {
          continue;
        }
        // A pagedesigner-bearing entity is a composition page even when the
        // page limit kept it out of this run's pages — never a plain entity.
        $bundle = $entity->bundle();
        // Pagedesigner-ecosystem bundles are editor infrastructure, never
        // migratable content (see discoverMigrationPages).
        if (str_starts_with($bundle, 'pagedesigner')) {
          continue;
        }
        if (!array_key_exists($bundle, $pd_fields_by_bundle)) {
          $pd_fields_by_bundle[$bundle] = $this->getPagedesignerFields($entityTypeId, $bundle, NULL);
        }
        if ($pd_fields_by_bundle[$bundle]) {
          $all_langcodes = $this->getExportableLangcodes($entity, TRUE);
          if ($this->getPagedesignerRootsByField($entity, $pd_fields_by_bundle[$bundle], $all_langcodes)) {
            continue;
          }
        }
        $langcodes = $this->getExportableLangcodes($entity, $includeUnpublished);
        if (!$langcodes) {
          continue;
        }
        $entries[] = $this->buildPlainEntityEntry($entity, $langcodes);
        if ($limit !== NULL && count($entries) >= $limit) {
          $storage->resetCache($chunk);
          break 2;
        }
      }
      $storage->resetCache($chunk);
    }

    return $entries;
  }

  /**
   * The manifest entry of one plain entity (without content_hash yet).
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string[] $langcodes
   *   Its exportable language codes.
   *
   * @return array
   *   The manifest entity entry.
   */
  protected function buildPlainEntityEntry(ContentEntityInterface $entity, array $langcodes): array {
    $entityTypeId = $entity->getEntityTypeId();
    $titles = [];
    $paths = [];
    $statuses = [];
    foreach ($langcodes as $langcode) {
      $translation = $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity;
      $titles[$langcode] = $translation->label();
      $paths[$langcode] = $this->getEntityPath($translation, $langcode);
      $statuses[$langcode] = $translation instanceof EntityPublishedInterface ? $translation->isPublished() : TRUE;
    }
    $entry = [
      'id' => $entityTypeId . ':' . $entity->id(),
      'entity_type' => $entityTypeId,
      'bundle' => $entity->bundle(),
      'entity_id' => is_numeric($entity->id()) ? (int) $entity->id() : $entity->id(),
      'uuid' => method_exists($entity, 'uuid') ? $entity->uuid() : NULL,
      'default_langcode' => $entity->language()->getId(),
      'langcodes' => $langcodes,
      'titles' => $titles,
      'paths' => $paths,
      'statuses' => $statuses,
      'export_file' => 'entities/' . preg_replace('/[^A-Za-z0-9_.-]+/', '-', $entityTypeId . '-' . $entity->id()) . '.json',
    ];
    return $entry + $this->buildEntityMetadata($entity, $langcodes);
  }

  /**
   * Base and bookkeeping fields no migration ever maps.
   *
   * Identity, workflow flags and revision metadata: the manifest already
   * carries what matters (title, status, dates, author, path), and the rest is
   * storage plumbing.
   */
  protected const SKIP_FIELDS = [
    'nid', 'vid', 'id', 'uuid', 'type', 'uid', 'title', 'status', 'created',
    'changed', 'promote', 'sticky', 'default_langcode', 'langcode', 'path',
    'menu_link', 'comment', 'revision_timestamp', 'revision_uid',
    'revision_log', 'revision_default', 'revision_translation_affected',
    'content_translation_source', 'content_translation_outdated',
    'metatag',
  ];

  /**
   * Field types that are plugin plumbing, never migratable content.
   *
   * SEO modules attach these under project-specific names
   * (`field_meta_tags`, `field_yoast_seo`), so the type is the only stable
   * way to recognise them.
   */
  protected const SKIP_FIELD_TYPES = ['metatag', 'yoast_seo'];

  /**
   * One translation's own field values, enriched and optionally sanitized.
   *
   * Shared by plain entities and pagedesigner pages: a composition page's node
   * carries content of its own (lead text, teaser image, documents) that the
   * element tree knows nothing about, and the migration cannot map what was
   * never exported.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The entity in the language being exported.
   * @param string $langcode
   *   That language.
   * @param bool $sanitizeLocalUrls
   *   Whether to rewrite local URLs.
   * @param string[] $additionalSkipFields
   *   Extra field names to omit — a page's pagedesigner field, whose tree is
   *   exported separately and must not be duplicated here.
   *
   * @return array
   *   Field name => field values.
   */
  /**
   * Declared schema of the fields an entity exports.
   *
   * The values alone cannot be migrated into a target field: a consumer that
   * only sees `[{"value": "..."}]` has to guess the type, and guesses cannot
   * create a field. This exports what Drupal actually declares, so target
   * setup can create the counterpart without asking a human to retype it.
   *
   * Language-independent, so it is exported once per entity rather than per
   * translation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity in its default language.
   * @param string[] $additionalSkipFields
   *   Extra field names to omit, matching collectEntityFields().
   *
   * @return array
   *   Field name => declared schema.
   */
  protected function collectFieldDefinitions(ContentEntityInterface $entity, array $additionalSkipFields = []): array {
    $skipFields = array_merge(self::SKIP_FIELDS, $additionalSkipFields);
    $definitions = [];
    foreach ($entity->getFieldDefinitions() as $fieldName => $definition) {
      if (in_array($fieldName, $skipFields, TRUE) || str_starts_with($fieldName, 'revision_')) {
        continue;
      }
      if (in_array($definition->getType(), self::SKIP_FIELD_TYPES, TRUE)) {
        continue;
      }
      if (!$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) {
        continue;
      }
      $settings = $definition->getSettings();
      $handlerSettings = $settings['handler_settings'] ?? [];
      $info = [
        'type' => $definition->getType(),
        // -1 means unlimited; the observed value count cannot reveal this.
        'cardinality' => (int) $definition->getFieldStorageDefinition()->getCardinality(),
        'label' => (string) $definition->getLabel(),
        // The editor-facing help text. A label says what a field is called,
        // this says what it is FOR — the one fact a reviewer mapping an
        // unfamiliar site's fields cannot reconstruct from a sample value.
        'description' => trim(strip_tags((string) $definition->getDescription())),
        'required' => (bool) $definition->isRequired(),
        'translatable' => (bool) $definition->isTranslatable(),
      ];
      if ($info['description'] === '') {
        unset($info['description']);
      }
      if (!empty($settings['target_type'])) {
        $info['target_type'] = (string) $settings['target_type'];
      }
      if (!empty($handlerSettings['target_bundles'])) {
        $info['target_bundles'] = array_values(array_map('strval', $handlerSettings['target_bundles']));
      }
      if (!empty($settings['max_length'])) {
        $info['max_length'] = (int) $settings['max_length'];
      }
      $definitions[$fieldName] = $info;
    }
    return $definitions;
  }

  protected function collectEntityFields(ContentEntityInterface $translation, string $langcode, bool $sanitizeLocalUrls, array $additionalSkipFields = []): array {
    $skipFields = array_merge(self::SKIP_FIELDS, $additionalSkipFields);
    $fields = [];
    foreach ($translation->getFieldDefinitions() as $fieldName => $definition) {
      if (in_array($fieldName, $skipFields, TRUE) || str_starts_with($fieldName, 'revision_')) {
        continue;
      }
      if (in_array($definition->getType(), self::SKIP_FIELD_TYPES, TRUE)) {
        continue;
      }
      if (!$translation->hasField($fieldName) || $translation->get($fieldName)->isEmpty()) {
        continue;
      }
      $values = $translation->get($fieldName)->getValue();
      $values = $this->enrichReferenceFieldValues($values, $definition, $langcode, $sanitizeLocalUrls);
      if ($sanitizeLocalUrls) {
        $values = $this->sanitizeFieldValues($values);
      }
      $fields[$fieldName] = $values;
    }
    return $fields;
  }

  /**
   * Export a plain (non-pagedesigner) entity's fields per translation.
   */
  public function exportPlainEntity(array $entry, bool $sanitizeLocalUrls): array {
    $storage = $this->entityTypeManager->getStorage((string) $entry['entity_type']);
    /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
    $entity = $storage->load($entry['entity_id']);

    $translations = [];
    foreach ($entry['langcodes'] as $langcode) {
      $translation = $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity;
      $translations[$langcode] = [
        'title' => $translation->label(),
        'status' => $translation instanceof EntityPublishedInterface ? $translation->isPublished() : TRUE,
        'fields' => $this->collectEntityFields($translation, $langcode, $sanitizeLocalUrls),
      ];
    }

    return [
      'schema_version' => self::MIGRATION_SCHEMA_VERSION,
      'id' => $entry['id'],
      'entity_type' => $entry['entity_type'],
      'bundle' => $entry['bundle'],
      'entity_id' => $entry['entity_id'],
      'uuid' => $entry['uuid'],
      'default_langcode' => $entry['default_langcode'],
      // Declared schema, once per entity: the values alone cannot tell a
      // consumer what field to create on the target.
      'field_definitions' => $this->collectFieldDefinitions($entity),
      'translations' => $translations,
    ];
  }

  /**
   * Export a pagedesigner element tree and all translations.
   *
   * @param int $elementId
   *   The root element ID to export.
   * @param string $langcode
   *   The default language code (will include all translations).
   * @param bool $sanitizeLocalUrls
   *   Whether absolute local URLs should be converted to relative paths.
   *
   * @return array
   *   Structured export data containing all elements and translations.
   *
   * @throws \Exception
   *   If element cannot be loaded.
   */
  public function export(int $elementId, string $langcode = 'de', bool $sanitizeLocalUrls = TRUE): array {
    /** @var \Drupal\pagedesigner\Entity\Element $root */
    $root = $this->entityTypeManager->getStorage('pagedesigner_element')->load($elementId);
    if (!$root) {
      throw new \Exception("Cannot load pagedesigner_element {$elementId}");
    }

    $logger = $this->loggerFactory->get('pagedesigner_export');
    $allLanguages = array_keys($this->languageManager->getLanguages());
    $defaultLangcode = $langcode;

    // Build a map of all element IDs in the tree for all available languages.
    $elementIds = [];
    foreach ($allLanguages as $langcode) {
      if ($root->hasTranslation($langcode)) {
        $visited = [];
        $elementIds = array_merge($elementIds, $this->collectElementIds($root, $langcode, $visited));
      }
    }
    $elementIds = array_values(array_unique($elementIds));
    $logger->notice("Exporting " . count($elementIds) . " elements from tree (root: " . $elementId . ").");

    // Export each element with all its translations.
    $data = [
      'root_id' => $elementId,
      'default_langcode' => $defaultLangcode,
      'exported_at' => time(),
      'elements' => [],
    ];

    foreach ($elementIds as $eid) {
      /** @var \Drupal\pagedesigner\Entity\Element $element */
      $element = $this->entityTypeManager->getStorage('pagedesigner_element')->load($eid);
      if (!$element) {
        $logger->warning("Could not load element " . $eid);
        continue;
      }

      $elementData = [];

      // Export each translation.
      foreach ($allLanguages as $lang) {
        if ($element->hasTranslation($lang)) {
          $translation = $element->getTranslation($lang);
          $elementData[$lang] = $this->exportTranslation($translation, $sanitizeLocalUrls);
        }
      }

      if ($elementData) {
        $data['elements'][$eid] = $elementData;
      }
    }

    $logger->notice('Exported ' . count($data['elements']) . ' elements.');
    return $data;
  }

  /**
   * Discover source pages/entities that contain pagedesigner root references.
   *
   * @param string $entityTypeId
   *   Content entity type ID.
   * @param array $options
   *   Discovery options.
   *
   * @return array
   *   Manifest page entries.
   *
   * @throws \Exception
   *   If the entity type cannot be exported.
   */
  protected function discoverMigrationPages(string $entityTypeId, array $options): array {
    $entityType = $this->entityTypeManager->getDefinition($entityTypeId, FALSE);
    if (!$entityType) {
      throw new \Exception("Unknown entity type: {$entityTypeId}");
    }
    if (!$entityType->entityClassImplements(ContentEntityInterface::class)) {
      throw new \Exception("Entity type is not a content entity: {$entityTypeId}");
    }

    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $bundleKey = $entityType->getKey('bundle');
    $idKey = $entityType->getKey('id') ?: 'id';
    $bundleFilter = $options['bundle'] ?? NULL;
    $fieldFilter = $options['field'] ?? NULL;
    $includeUnpublished = (bool) ($options['include_unpublished'] ?? FALSE);
    $sanitizeLocalUrls = (bool) ($options['sanitize_local_urls'] ?? TRUE);
    $limit = isset($options['limit']) && $options['limit'] !== NULL && $options['limit'] !== '' ? (int) $options['limit'] : NULL;
    $bundles = $this->getBundles($entityTypeId, $bundleFilter);
    if ($scopedBundles = $this->scopeBundles($options)) {
      $bundles = array_values(array_intersect($bundles, $scopedBundles));
    }
    $pages = [];

    foreach ($bundles as $bundle) {
      // Pagedesigner-ecosystem bundles (pagedesigner_part reusable snippets
      // etc.) are editor infrastructure, not site content — their markup is
      // already inlined where pages use them. Never migrate them.
      if (str_starts_with($bundle, 'pagedesigner')) {
        continue;
      }
      $pagedesignerFields = $this->getPagedesignerFields($entityTypeId, $bundle, $fieldFilter);
      if (!$pagedesignerFields) {
        continue;
      }

      $query = $storage->getQuery()
        ->accessCheck(FALSE)
        ->sort($idKey, 'ASC');

      if ($bundleKey && $bundle !== $entityTypeId) {
        $query->condition($bundleKey, $bundle);
      }

      $fieldGroup = $query->orConditionGroup();
      foreach ($pagedesignerFields as $fieldName) {
        $fieldGroup->exists($fieldName);
      }
      $query->condition($fieldGroup);
      $this->applyDomainScope($query, $entityTypeId, $options);

      $remaining = $limit !== NULL ? $limit - count($pages) : NULL;
      if ($remaining !== NULL && $remaining <= 0) {
        break;
      }
      if ($remaining !== NULL) {
        $query->range(0, $remaining);
      }

      $entityIds = $query->execute();
      if (!$entityIds) {
        continue;
      }

      foreach (array_chunk(array_values($entityIds), self::LOAD_CHUNK_SIZE) as $chunk) {
        /** @var \Drupal\Core\Entity\ContentEntityInterface[] $entities */
        $entities = $storage->loadMultiple($chunk);
        foreach ($entities as $entity) {
          foreach ($this->pageEntriesFor($entity, $pagedesignerFields, $includeUnpublished, $sanitizeLocalUrls) as $entry) {
            $pages[] = $entry;
            if ($limit !== NULL && count($pages) >= $limit) {
              $storage->resetCache($chunk);
              break 4;
            }
          }
        }
        $storage->resetCache($chunk);
      }
    }

    $this->stampCompositionSize($pages);

    return $pages;
  }

  /**
   * The manifest page entries of one entity: one per exportable root.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity.
   * @param string[] $pagedesignerFields
   *   The bundle's pagedesigner fields.
   * @param bool $includeUnpublished
   *   Whether unpublished translations are included.
   * @param bool $sanitizeLocalUrls
   *   Whether to rewrite local URLs.
   *
   * @return array
   *   Manifest page entries; empty when no exportable translation has a root.
   */
  protected function pageEntriesFor(ContentEntityInterface $entity, array $pagedesignerFields, bool $includeUnpublished, bool $sanitizeLocalUrls): array {
    $langcodes = $this->getExportableLangcodes($entity, $includeUnpublished);
    if (!$langcodes) {
      return [];
    }
    $rootsByField = $this->getPagedesignerRootsByField($entity, $pagedesignerFields, $langcodes);
    $rootCount = array_sum(array_map('count', $rootsByField));
    $entries = [];
    foreach ($rootsByField as $fieldName => $rootIds) {
      foreach ($rootIds as $rootId) {
        $entries[] = $this->buildPageManifestEntry($entity, $fieldName, (string) $rootId, $langcodes, $rootCount > 1, $sanitizeLocalUrls);
      }
    }
    return $entries;
  }

  /**
   * One slice of the site's entities, classified as pages or plain entities.
   *
   * The paged form of buildMigrationManifest() + discoverPlainEntities(), for
   * a caller bound by the PHP limits of a web request: it walks the entity
   * ids in ascending order, `$batchSize` at a time after `$afterId`, and
   * sorts each entity exactly as the two unpaged walks do — an entity with a
   * pagedesigner root in any translation is a page (and never a plain
   * entity, even when none of its rooted translations is exportable), every
   * other entity outside the `pagedesigner*` bundles is plain.
   *
   * @param array $options
   *   Export options (entity_type, bundle, field, include_unpublished,
   *   sanitize_local_urls). `limit` and `entity_limit` do not apply: the
   *   caller decides how many slices it reads.
   * @param int $afterId
   *   The last entity id of the previous slice; 0 for the first.
   * @param int $batchSize
   *   Entities per slice.
   *
   * @return array
   *   `{pages, entities, paging: {after_id, next_after_id, scanned, total}}`;
   *   `next_after_id` is NULL on the last slice.
   */
  public function discoverEntityBatch(array $options, int $afterId, int $batchSize): array {
    $entityTypeId = (string) ($options['entity_type'] ?? 'node');
    $entityType = $this->entityTypeManager->getDefinition($entityTypeId, FALSE);
    if (!$entityType || !$entityType->entityClassImplements(ContentEntityInterface::class)) {
      throw new \Exception("Entity type is not a content entity: {$entityTypeId}");
    }
    $batchSize = max(1, $batchSize);
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $idKey = $entityType->getKey('id') ?: 'id';
    $bundleKey = $entityType->getKey('bundle');
    $bundleFilter = $options['bundle'] ?? NULL;
    $fieldFilter = $options['field'] ?? NULL;
    $includeUnpublished = (bool) ($options['include_unpublished'] ?? FALSE);
    $sanitizeLocalUrls = (bool) ($options['sanitize_local_urls'] ?? TRUE);

    $base = $storage->getQuery()->accessCheck(FALSE);
    if ($bundleFilter && $bundleKey) {
      $base->condition($bundleKey, $bundleFilter);
    }
    $this->applyBundleScope($base, $entityType, $options);
    $this->applyDomainScope($base, $entityTypeId, $options);
    // An entity without a published translation yields neither a page nor a
    // plain entity; the query leaves it out instead of loading it for that.
    $publishedKey = $entityType->getKey('published');
    if (!$includeUnpublished && $publishedKey) {
      $base->condition($publishedKey, 1);
    }
    $total = (int) (clone $base)->count()->execute();
    $ids = array_values((clone $base)
      ->condition($idKey, $afterId, '>')
      ->sort($idKey, 'ASC')
      ->range(0, $batchSize)
      ->execute());

    $pages = [];
    $entities = [];
    $pdFields = [];
    $allPdFields = [];
    foreach ($storage->loadMultiple($ids) as $entity) {
      /** @var \Drupal\Core\Entity\ContentEntityInterface $entity */
      $bundle = $entity->bundle();
      // Pagedesigner-ecosystem bundles are editor infrastructure, never
      // migratable content (see discoverMigrationPages).
      if (str_starts_with($bundle, 'pagedesigner')) {
        continue;
      }
      $pdFields[$bundle] ??= $this->getPagedesignerFields($entityTypeId, $bundle, $fieldFilter);
      $allPdFields[$bundle] ??= $this->getPagedesignerFields($entityTypeId, $bundle, NULL);
      if ($allPdFields[$bundle]
        && $this->getPagedesignerRootsByField($entity, $allPdFields[$bundle], $this->getExportableLangcodes($entity, TRUE))) {
        if ($pdFields[$bundle]) {
          array_push($pages, ...$this->pageEntriesFor($entity, $pdFields[$bundle], $includeUnpublished, $sanitizeLocalUrls));
        }
        continue;
      }
      $langcodes = $this->getExportableLangcodes($entity, $includeUnpublished);
      if ($langcodes) {
        $entities[] = $this->buildPlainEntityEntry($entity, $langcodes);
      }
    }
    $storage->resetCache($ids);
    $this->stampCompositionSize($pages);

    $last = $ids ? end($ids) : NULL;
    return [
      'pages' => $pages,
      'entities' => $entities,
      'paging' => [
        'after_id' => $afterId,
        'next_after_id' => count($ids) >= $batchSize && $last !== NULL ? (int) $last : NULL,
        'scanned' => count($ids),
        'total' => $total,
      ],
    ];
  }

  /**
   * The bundles an export is scoped to (`bundles` option); [] for all.
   *
   * @param array $options
   *   Export options.
   *
   * @return string[]
   *   Bundle ids.
   */
  protected function scopeBundles(array $options): array {
    $bundles = $options['bundles'] ?? [];
    return array_values(array_unique(array_filter(array_map('strval', is_array($bundles) ? $bundles : []))));
  }

  /**
   * Restrict an entity query to the `bundles` option.
   */
  protected function applyBundleScope(QueryInterface $query, EntityTypeInterface $entityType, array $options): void {
    $bundles = $this->scopeBundles($options);
    $bundleKey = $entityType->getKey('bundle');
    if ($bundles && $bundleKey) {
      $query->condition($bundleKey, $bundles, 'IN');
    }
  }

  /**
   * Restrict an entity query to the `domain` option (Domain Source).
   *
   * Leaves out the entities assigned to ANOTHER domain. An entity without a
   * domain — a bundle that has no such field, or a node nobody assigned — is
   * served under whichever domain is asked for and stays in.
   */
  protected function applyDomainScope(QueryInterface $query, string $entityTypeId, array $options): void {
    $domain = (string) ($options['domain'] ?? '');
    if ($domain === '' || !$this->hasDomainSource($entityTypeId)) {
      return;
    }
    $query->condition($query->orConditionGroup()
      ->condition(self::DOMAIN_SOURCE_FIELD, $domain)
      ->notExists(self::DOMAIN_SOURCE_FIELD));
  }

  /**
   * Whether the entity type's entities carry a Domain Source assignment.
   */
  protected function hasDomainSource(string $entityTypeId): bool {
    return $this->entityTypeManager->hasDefinition('domain')
      && isset($this->entityFieldManager->getFieldStorageDefinitions($entityTypeId)[self::DOMAIN_SOURCE_FIELD]);
  }

  /**
   * What the site holds, counted and never loaded.
   *
   * The paged manifest walks every entity to tell pages from plain entities.
   * That is the right cost for a site that is mostly pages, and the wrong one
   * for a site that also keeps tens of thousands of products or wish lists as
   * nodes: a consumer first needs to know what is there, to decide what it
   * reads. Every figure here is a count query.
   *
   * @param array $options
   *   Export options (entity_type).
   *
   * @return array
   *   `{entity_type, total, published, bundles: [{bundle, label, total,
   *   published, pagedesigner_fields, pagedesigner_roots, domain_field}],
   *   domains: [{id, host, default, active, published, bundles}]}`. A bundle's
   *   `pagedesigner_roots` counts its published entities that have a
   *   pagedesigner root — composed or not, see stampCompositionSize().
   *   `domains` is there on a Domain Source site only; a domain's `bundles`
   *   maps a bundle to its published entities assigned to that domain.
   */
  public function contentInventory(array $options = []): array {
    $entityTypeId = (string) ($options['entity_type'] ?? 'node');
    $entityType = $this->entityTypeManager->getDefinition($entityTypeId, FALSE);
    if (!$entityType || !$entityType->entityClassImplements(ContentEntityInterface::class)) {
      throw new \Exception("Entity type is not a content entity: {$entityTypeId}");
    }
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    $bundleKey = $entityType->getKey('bundle');
    $publishedKey = $entityType->getKey('published');
    $count = static function (array $conditions = [], array $exists = []) use ($storage): int {
      $query = $storage->getQuery()->accessCheck(FALSE);
      foreach ($conditions as $field => $value) {
        $query->condition($field, $value);
      }
      if ($exists) {
        $group = $query->orConditionGroup();
        foreach ($exists as $field) {
          $group->exists($field);
        }
        $query->condition($group);
      }
      return (int) $query->count()->execute();
    };
    $published = $publishedKey ? [$publishedKey => 1] : [];
    $hasDomains = $this->hasDomainSource($entityTypeId);

    $bundles = [];
    $domainBundles = [];
    $bundleInfo = $this->entityTypeBundleInfo->getBundleInfo($entityTypeId);
    foreach ($this->getBundles($entityTypeId, NULL) as $bundle) {
      $ofBundle = $bundleKey && $bundle !== $entityTypeId ? [$bundleKey => $bundle] : [];
      $total = $count($ofBundle);
      if (!$total) {
        continue;
      }
      // Editor infrastructure, never migratable content (see
      // discoverMigrationPages): counted nowhere, like the manifest.
      if (str_starts_with($bundle, 'pagedesigner')) {
        continue;
      }
      $pdFields = $this->getPagedesignerFields($entityTypeId, $bundle, NULL);
      $domainField = $hasDomains
        && isset($this->entityFieldManager->getFieldDefinitions($entityTypeId, $bundle)[self::DOMAIN_SOURCE_FIELD]);
      if ($domainField) {
        $domainBundles[] = $bundle;
      }
      $bundles[] = [
        'bundle' => $bundle,
        'label' => (string) ($bundleInfo[$bundle]['label'] ?? $bundle),
        'total' => $total,
        'published' => $count($ofBundle + $published),
        'pagedesigner_fields' => $pdFields,
        'pagedesigner_roots' => $pdFields ? $count($ofBundle + $published, $pdFields) : 0,
        'domain_field' => $domainField,
      ];
    }

    $inventory = [
      'entity_type' => $entityTypeId,
      'total' => array_sum(array_column($bundles, 'total')),
      'published' => array_sum(array_column($bundles, 'published')),
      'bundles' => $bundles,
    ];
    if (!$hasDomains) {
      return $inventory;
    }

    $active = NULL;
    try {
      // @phpstan-ignore-next-line Optional service of the Domain module.
      $active = \Drupal::hasService('domain.negotiator') ? \Drupal::service('domain.negotiator')->getActiveDomain() : NULL;
    }
    catch (\Throwable) {
      // No active domain: every domain is reported as inactive.
    }
    // The active domain is reported under the host the export was asked on:
    // that is the host its pages' relative paths resolve against, and it can
    // differ from the domain record's when the request matched an alias.
    $requestHost = strtolower((string) parse_url((string) $this->getBaseUrl(), PHP_URL_HOST));
    $inventory['domains'] = [];
    foreach ($this->entityTypeManager->getStorage('domain')->loadMultiple() as $domain) {
      $isActive = $active !== NULL && $active->id() === $domain->id();
      $host = strtolower((string) (method_exists($domain, 'getHostname') ? $domain->getHostname() : $domain->get('hostname')));
      $perBundle = [];
      foreach ($domainBundles as $bundle) {
        $assigned = $count([$bundleKey => $bundle, self::DOMAIN_SOURCE_FIELD => $domain->id()] + $published);
        if ($assigned) {
          $perBundle[$bundle] = $assigned;
        }
      }
      $inventory['domains'][] = [
        'id' => (string) $domain->id(),
        'host' => $isActive && $requestHost !== '' ? $requestHost : $host,
        'default' => method_exists($domain, 'isDefault') && $domain->isDefault(),
        'active' => $isActive,
        'published' => array_sum($perBundle),
        'bundles' => $perBundle,
      ];
    }
    return $inventory;
  }

  /**
   * Plain-entity manifest entries for the given "entity_type:id" keys.
   *
   * What get_entities needs when the caller already knows which entities it
   * wants (from a paged manifest): it loads those and nothing else, instead
   * of rediscovering the whole site per call.
   *
   * @param string[] $keys
   *   "entity_type:id" keys.
   * @param array $options
   *   Export options (include_unpublished).
   *
   * @return array
   *   Manifest entity entries, in key order; unknown keys and entities
   *   without an exportable translation are left out.
   */
  public function plainEntityEntries(array $keys, array $options): array {
    $includeUnpublished = (bool) ($options['include_unpublished'] ?? FALSE);
    $idsByType = [];
    foreach ($keys as $key) {
      [$type, $id] = array_pad(explode(':', (string) $key, 2), 2, '');
      if ($type !== '' && $id !== '' && $this->entityTypeManager->hasDefinition($type)) {
        $idsByType[$type][] = $id;
      }
    }
    $entries = [];
    foreach ($idsByType as $type => $ids) {
      foreach ($this->entityTypeManager->getStorage($type)->loadMultiple($ids) as $entity) {
        if (!$entity instanceof ContentEntityInterface) {
          continue;
        }
        $langcodes = $this->getExportableLangcodes($entity, $includeUnpublished);
        if ($langcodes) {
          $entries[] = $this->buildPlainEntityEntry($entity, $langcodes);
        }
      }
    }
    return $entries;
  }

  /**
   * Stamp each page with how many elements its composition root holds.
   *
   * A bundle can carry a PageDesigner field and still have nothing in it: on
   * the Trachtverein fleet every bundle has `field_pagedesigner_content`, and
   * 879 of 945 roots are childless. The consumer fetches one tree per page, so
   * without this it spends 879 round-trips discovering that those pages have
   * no composition — and the node's own fields, which is all they actually
   * carry, are already on this manifest entry.
   *
   * Two figures, answering two different questions:
   *
   * - `pagedesigner_child_count` — the root's DIRECT children. One field read
   *   per root, and enough to skip a tree fetch: a root with no children holds
   *   nothing, always.
   * - `pagedesigner_content_count` — the CONTENT elements anywhere under the
   *   root. This is the one a consumer classifies on. Every node with the field
   *   gets a root container whether or not anyone ever composed the page, and
   *   an editor who adds a row and deletes its contents leaves a child behind
   *   that carries nothing: on the direct count that page reads as composed,
   *   and a reviewer gets a row for a page with nothing on it.
   *
   * The recursive figure is no more expensive than the direct one, because
   * every descendant carries a denormalised root reference (`container`): one
   * grouped count over the whole site, no tree walk. It is omitted entirely
   * when the database is unavailable, and the consumer then falls back to the
   * direct count exactly as it did before this existed.
   */
  protected function stampCompositionSize(array &$pages): void {
    $rootIds = [];
    foreach ($pages as $page) {
      $rootId = (int) ($page['pagedesigner_root_id'] ?? 0);
      if ($rootId) {
        $rootIds[$rootId] = TRUE;
      }
    }
    if (!$rootIds) {
      return;
    }

    // One load for the whole site: per-page loads would trade the consumer's
    // round-trips for our own.
    $roots = $this->entityTypeManager->getStorage('pagedesigner_element')
      ->loadMultiple(array_keys($rootIds));
    $contentCounts = $this->contentElementCounts(array_keys($rootIds));

    foreach ($pages as &$page) {
      $rootId = (int) ($page['pagedesigner_root_id'] ?? 0);
      $root = $roots[$rootId] ?? NULL;
      if ($root === NULL) {
        continue;
      }
      $page['pagedesigner_child_count'] = $root->hasField('children')
        ? $root->get('children')->count()
        : 0;
      if ($contentCounts !== NULL) {
        $page['pagedesigner_content_count'] = $contentCounts[$rootId] ?? 0;
      }
    }
    unset($page);
  }

  /**
   * Content elements under each root, keyed by root id.
   *
   * @param int[] $rootIds
   *   The composition roots to count under.
   *
   * @return array<int,int>|null
   *   Root id → content element count, or NULL when the count cannot be taken
   *   (no database, or an element schema this query does not recognise). NULL
   *   means "not measured" and must not be read as zero.
   */
  protected function contentElementCounts(array $rootIds): ?array {
    if ($this->database === NULL || !$rootIds) {
      return NULL;
    }

    $table = 'pagedesigner_element_field_data';
    try {
      $schema = $this->database->schema();
      if (!$schema->tableExists($table)) {
        return NULL;
      }
      // Without these two the question cannot be asked at all; the caller then
      // falls back to the direct child count.
      foreach (['id', 'container', 'type'] as $column) {
        if (!$schema->fieldExists($table, $column)) {
          return NULL;
        }
      }
      $query = $this->database->select($table, 'e');
      $query->addField('e', 'container', 'root_id');
      // DISTINCT because the data table carries one row per translation and a
      // translated element would otherwise count once per language.
      $query->addExpression('COUNT(DISTINCT e.id)', 'total');
      $query->condition('e.container', $rootIds, 'IN');
      $query->condition('e.type', self::NON_CONTENT_ELEMENT_TYPES, 'NOT IN');
      // Soft-deleted elements are not rendered, so they are not content — the
      // same test the renderer applies. Skipped rather than fatal where the
      // column does not exist: over-counting keeps a page in the reviewer's
      // hands, which is the safe direction to be wrong in.
      if ($schema->fieldExists($table, 'deleted')) {
        $deleted = $query->orConditionGroup()
          ->condition('e.deleted', 0)
          ->isNull('e.deleted');
        $query->condition($deleted);
      }
      $query->groupBy('e.container');

      $counts = [];
      foreach ($query->execute() as $row) {
        $counts[(int) $row->root_id] = (int) $row->total;
      }
      return $counts;
    }
    catch (\Exception $error) {
      // A schema that does not match (an older pagedesigner, a different
      // storage backend) must not fail the manifest: the consumer degrades to
      // the direct child count.
      $this->loggerFactory->get('pagedesigner_export')->warning(
        'Could not count composition content elements: @message',
        ['@message' => $error->getMessage()],
      );
      return NULL;
    }
  }

  /**
   * Get bundle IDs for an entity type.
   *
   * @param string $entityTypeId
   *   Entity type ID.
   * @param string|null $bundleFilter
   *   Optional bundle filter.
   *
   * @return string[]
   *   Bundle IDs.
   */
  protected function getBundles(string $entityTypeId, ?string $bundleFilter): array {
    if ($bundleFilter) {
      return [$bundleFilter];
    }

    $bundleInfo = $this->entityTypeBundleInfo->getBundleInfo($entityTypeId);
    return $bundleInfo ? array_keys($bundleInfo) : [$entityTypeId];
  }

  /**
   * Get pagedesigner entity reference fields for a bundle.
   *
   * @param string $entityTypeId
   *   Entity type ID.
   * @param string $bundle
   *   Bundle ID.
   * @param string|null $fieldFilter
   *   Optional field filter.
   *
   * @return string[]
   *   Field names.
   */
  protected function getPagedesignerFields(string $entityTypeId, string $bundle, ?string $fieldFilter): array {
    $fields = [];
    $definitions = $this->entityFieldManager->getFieldDefinitions($entityTypeId, $bundle);
    foreach ($definitions as $fieldName => $definition) {
      if ($fieldFilter && $fieldName !== $fieldFilter) {
        continue;
      }
      if ($definition->getSetting('target_type') === 'pagedesigner_element' && in_array($definition->getType(), ['entity_reference', 'entity_reference_revisions', 'pagedesigner_item'], TRUE)) {
        $fields[] = $fieldName;
      }
    }

    return $fields;
  }

  /**
   * Get exportable language codes for an entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity.
   * @param bool $includeUnpublished
   *   Whether unpublished translations are included.
   *
   * @return string[]
   *   Language codes.
   */
  protected function getExportableLangcodes(ContentEntityInterface $entity, bool $includeUnpublished): array {
    $defaultLangcode = $entity->language()->getId();
    $languages = [$defaultLangcode => $defaultLangcode];
    if ($entity->isTranslatable()) {
      foreach ($entity->getTranslationLanguages() as $langcode => $language) {
        $languages[$langcode] = $langcode;
      }
    }

    $exportable = [];
    foreach ($languages as $langcode) {
      $translation = $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity;
      if (!$includeUnpublished && $translation instanceof EntityPublishedInterface && !$translation->isPublished()) {
        continue;
      }
      $exportable[] = $langcode;
    }

    usort($exportable, static function (string $a, string $b) use ($defaultLangcode): int {
      if ($a === $defaultLangcode) {
        return -1;
      }
      if ($b === $defaultLangcode) {
        return 1;
      }
      return $a <=> $b;
    });

    return array_values(array_unique($exportable));
  }

  /**
   * Collect pagedesigner root IDs grouped by field for exportable translations.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity.
   * @param string[] $fieldNames
   *   Candidate pagedesigner fields.
   * @param string[] $langcodes
   *   Exportable language codes.
   *
   * @return array
   *   Root IDs keyed by field name.
   */
  protected function getPagedesignerRootsByField(ContentEntityInterface $entity, array $fieldNames, array $langcodes): array {
    $rootsByField = [];
    foreach ($fieldNames as $fieldName) {
      $rootIds = [];
      foreach ($langcodes as $langcode) {
        $translation = $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity;
        if (!$translation->hasField($fieldName) || $translation->get($fieldName)->isEmpty()) {
          continue;
        }
        foreach ($translation->get($fieldName)->getValue() as $item) {
          if (!empty($item['target_id'])) {
            $rootIds[(string) $item['target_id']] = (string) $item['target_id'];
          }
        }
      }
      if ($rootIds) {
        $rootsByField[$fieldName] = array_values($rootIds);
      }
    }

    return $rootsByField;
  }

  /**
   * Build a manifest page entry for one source entity/root pair.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity.
   * @param string $fieldName
   *   Pagedesigner field name.
   * @param string $rootId
   *   Pagedesigner root element ID.
   * @param string[] $langcodes
   *   Exported language codes.
   * @param bool $forceUniqueId
   *   Whether the page ID should include field/root details.
   *
   * @return array
   *   Manifest page entry.
   */
  protected function buildPageManifestEntry(ContentEntityInterface $entity, string $fieldName, string $rootId, array $langcodes, bool $forceUniqueId, bool $sanitizeLocalUrls = TRUE): array {
    $entityTypeId = $entity->getEntityTypeId();
    $entityId = (string) $entity->id();
    $defaultLangcode = $entity->language()->getId();
    $titles = [];
    $paths = [];
    $statuses = [];

    foreach ($langcodes as $langcode) {
      $translation = $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity;
      $titles[$langcode] = $translation->label();
      $paths[$langcode] = $this->getEntityPath($translation, $langcode);
      $statuses[$langcode] = $translation instanceof EntityPublishedInterface ? $translation->isPublished() : TRUE;
    }

    $pageId = "{$entityTypeId}:{$entityId}";
    if ($forceUniqueId) {
      $pageId .= ":{$fieldName}:root:{$rootId}";
    }

    $entry = [
      'id' => $pageId,
      'entity_type' => $entityTypeId,
      'bundle' => $entity->bundle(),
      'source_entity_id' => is_numeric($entityId) ? (int) $entityId : $entityId,
      'entity_id' => is_numeric($entityId) ? (int) $entityId : $entityId,
      'default_langcode' => $defaultLangcode,
      'languages' => $langcodes,
      'langcodes' => $langcodes,
      'titles' => $titles,
      'title' => $titles,
      'paths' => $paths,
      'path' => $paths,
      'status' => $statuses[$defaultLangcode] ?? reset($statuses),
      'statuses' => $statuses,
      'pagedesigner_root_id' => $rootId,
      'pagedesigner_field' => $fieldName,
      'export_file' => 'pages/' . $this->buildPageExportFilename($entityTypeId, $entityId, $fieldName, $rootId, $forceUniqueId),
    ];

    if (method_exists($entity, 'uuid')) {
      $entry['uuid'] = $entity->uuid();
    }

    $entry += $this->buildEntityMetadata($entity, $langcodes, $sanitizeLocalUrls, [$fieldName]);

    return $entry;
  }

  /**
   * Build schema 0.2.0 entity metadata for one manifest page entry.
   *
   * Everything here is additive and null-safe so 0.1.x consumers keep
   * working: dates and authorship per translation, taxonomy assignments,
   * menu placement, and redirects pointing at the entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity.
   * @param string[] $langcodes
   *   Exported language codes.
   *
   * @return array
   *   Metadata keys to merge into the manifest entry.
   */
  protected function buildEntityMetadata(ContentEntityInterface $entity, array $langcodes, bool $sanitizeLocalUrls = TRUE, array $skipFields = []): array {
    $created = [];
    $changed = [];
    $authors = [];
    $fields = [];
    foreach ($langcodes as $langcode) {
      $translation = $entity->hasTranslation($langcode) ? $entity->getTranslation($langcode) : $entity;
      $translationFields = $this->collectEntityFields($translation, $langcode, $sanitizeLocalUrls, $skipFields);
      if ($translationFields) {
        $fields[$langcode] = $translationFields;
      }
      if (method_exists($translation, 'getCreatedTime')) {
        $created[$langcode] = (int) $translation->getCreatedTime();
      }
      if ($translation instanceof EntityChangedInterface) {
        $changed[$langcode] = (int) $translation->getChangedTime();
      }
      if ($translation instanceof EntityOwnerInterface) {
        $owner = $translation->getOwner();
        $authors[$langcode] = [
          'uid' => (int) $translation->getOwnerId(),
          'name' => $owner ? $owner->getDisplayName() : NULL,
        ];
      }
    }

    $metadata = [];
    if ($created) {
      $metadata['created'] = $created;
    }
    if ($changed) {
      $metadata['changed'] = $changed;
    }
    if ($authors) {
      $metadata['authors'] = $authors;
    }
    // The node's own fields, per language. A composition page carries content
    // the element tree knows nothing about — lead text, teaser image,
    // documents — and the migration cannot map what was never exported.
    if ($fields) {
      $metadata['fields'] = $fields;
      $metadata['field_definitions'] = $this->collectFieldDefinitions($entity, $skipFields);
    }

    $taxonomies = $this->buildTaxonomyAssignments($entity);
    if ($taxonomies) {
      $metadata['taxonomies'] = $taxonomies;
    }
    $menuLinks = $this->buildMenuPlacement($entity);
    if ($menuLinks) {
      $metadata['menu_links'] = $menuLinks;
    }
    $redirects = $this->buildRedirects($entity);
    if ($redirects) {
      $metadata['redirects'] = $redirects;
    }

    return $metadata;
  }

  /**
   * Collect taxonomy-term assignments from the entity's reference fields.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity (default translation; term identity is shared).
   *
   * @return array
   *   One entry per populated taxonomy reference field.
   */
  protected function buildTaxonomyAssignments(ContentEntityInterface $entity): array {
    $assignments = [];
    foreach ($entity->getFieldDefinitions() as $fieldName => $definition) {
      if ($definition->getSetting('target_type') !== 'taxonomy_term') {
        continue;
      }
      if (!$entity->hasField($fieldName) || $entity->get($fieldName)->isEmpty()) {
        continue;
      }
      $terms = [];
      foreach ($entity->get($fieldName) as $item) {
        $term = $item->entity;
        if (!$term instanceof ContentEntityInterface) {
          continue;
        }
        $labels = [];
        foreach ($term->getTranslationLanguages() as $termLangcode => $language) {
          $labels[$termLangcode] = $term->getTranslation($termLangcode)->label();
        }
        $terms[] = [
          'tid' => is_numeric($term->id()) ? (int) $term->id() : $term->id(),
          'uuid' => method_exists($term, 'uuid') ? $term->uuid() : NULL,
          'name' => $term->label(),
          'labels' => $labels,
          'vocabulary' => $term->bundle(),
        ];
      }
      if ($terms) {
        $assignments[] = [
          'field' => $fieldName,
          'terms' => $terms,
        ];
      }
    }

    return $assignments;
  }

  /**
   * Collect menu placement for a node entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity.
   *
   * @return array
   *   Menu link entries ({menu_name, title, parent, weight, enabled}).
   */
  protected function buildMenuPlacement(ContentEntityInterface $entity): array {
    if (!$this->menuLinkManager || $entity->getEntityTypeId() !== 'node') {
      return [];
    }

    $links = [];
    try {
      $instances = $this->menuLinkManager->loadLinksByRoute('entity.node.canonical', ['node' => $entity->id()]);
    }
    catch (\Exception) {
      return [];
    }
    foreach ($instances as $instance) {
      $links[] = [
        'menu_name' => $instance->getMenuName(),
        'title' => (string) $instance->getTitle(),
        'parent' => $instance->getParent() ?: NULL,
        'weight' => (int) $instance->getWeight(),
        'enabled' => (bool) $instance->isEnabled(),
      ];
    }

    return $links;
  }

  /**
   * The source site's search setup, for a consumer deciding the target's.
   *
   * Search results on a Pagedesigner page are a views block over a Search
   * API index; the block id alone (`views_block__search_api_block_4`) does
   * not say so reliably, and it never says which backend serves it. The
   * servers' backend plugin ids (`search_api_solr`, `search_api_db`,
   * `elasticsearch_connector`, …) are what a target has to reproduce or
   * replace, so they travel in the manifest. Empty lists when Search API is
   * not installed; any storage failure degrades to the same shape.
   *
   * @return array
   *   {installed, backend_modules, servers[], indexes[], views[]}.
   */
  protected function searchSummary(): array {
    $summary = [
      'installed' => (bool) ($this->moduleHandler && $this->moduleHandler->moduleExists('search_api')),
      'backend_modules' => [],
      'servers' => [],
      'indexes' => [],
      'views' => [],
    ];
    if (!$summary['installed']) {
      return $summary;
    }
    foreach (['search_api_solr', 'search_api_db', 'elasticsearch_connector', 'search_api_opensearch', 'search_api_algolia'] as $module) {
      if ($this->moduleHandler->moduleExists($module)) {
        $summary['backend_modules'][] = $module;
      }
    }
    try {
      if ($this->entityTypeManager->hasDefinition('search_api_server')) {
        foreach ($this->entityTypeManager->getStorage('search_api_server')->loadMultiple() as $server) {
          $summary['servers'][] = [
            'id' => $server->id(),
            'label' => (string) $server->label(),
            'backend' => method_exists($server, 'getBackendId') ? (string) $server->getBackendId() : NULL,
            'status' => (bool) $server->status(),
          ];
        }
      }
      if ($this->entityTypeManager->hasDefinition('search_api_index')) {
        foreach ($this->entityTypeManager->getStorage('search_api_index')->loadMultiple() as $index) {
          $datasources = [];
          if (method_exists($index, 'getDatasources')) {
            foreach ($index->getDatasources() as $datasource) {
              $configuration = method_exists($datasource, 'getConfiguration') ? $datasource->getConfiguration() : [];
              $datasources[$datasource->getEntityTypeId()] = array_values($configuration['bundles']['selected'] ?? []);
            }
          }
          $summary['indexes'][] = [
            'id' => $index->id(),
            'label' => (string) $index->label(),
            'server' => method_exists($index, 'getServerId') ? $index->getServerId() : NULL,
            'status' => (bool) $index->status(),
            'datasources' => $datasources,
          ];
        }
      }
      if ($this->entityTypeManager->hasDefinition('view')) {
        foreach ($this->entityTypeManager->getStorage('view')->loadMultiple() as $view) {
          $baseTable = (string) $view->get('base_table');
          if (!str_starts_with($baseTable, 'search_api_index_')) {
            continue;
          }
          $summary['views'][] = [
            'id' => $view->id(),
            'label' => (string) $view->label(),
            'index' => substr($baseTable, strlen('search_api_index_')),
            'status' => (bool) $view->status(),
            'displays' => array_keys((array) $view->get('display')),
          ];
        }
      }
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('pagedesigner_export')->warning('Search summary incomplete: @message', ['@message' => $e->getMessage()]);
    }
    return $summary;
  }

  /**
   * Collect redirects that point at the entity's canonical path.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity.
   *
   * @return array
   *   Redirect entries ({source, langcode, status_code}).
   */
  protected function buildRedirects(ContentEntityInterface $entity): array {
    if (!$this->moduleHandler || !$this->moduleHandler->moduleExists('redirect')) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('redirect');

    $redirects = [];
    try {
      $ids = $storage->getQuery()
        ->accessCheck(FALSE)
        ->condition('redirect_redirect__uri', [
          'internal:/' . $entity->getEntityTypeId() . '/' . $entity->id(),
          'entity:' . $entity->getEntityTypeId() . '/' . $entity->id(),
        ], 'IN')
        ->execute();
    }
    catch (\Exception) {
      return [];
    }
    foreach ($storage->loadMultiple($ids) as $redirect) {
      $source = method_exists($redirect, 'getSourcePathWithQuery') ? $redirect->getSourcePathWithQuery() : NULL;
      $redirects[] = [
        'source' => $source,
        'langcode' => $redirect->language()->getId(),
        'status_code' => method_exists($redirect, 'getStatusCode') ? (int) $redirect->getStatusCode() : NULL,
      ];
    }

    return $redirects;
  }

  /**
   * What a placed block is, from its configuration.
   *
   * A Pagedesigner `block` element holds the id of a block config entity
   * (`views_block__news_teaser_block_1`); the id is the only fact about the
   * block the export carried, and a consumer had to guess from its spelling
   * what the block lists and how. The block's plugin says what it is; for a
   * views block the view display says the rest: which entity type and
   * bundles it lists, whether it takes the current page as a contextual
   * argument, which filters the visitor can set and which are fixed (with
   * the terms they are fixed to), how many items a page shows. The consumer
   * decides from these what the target lists; nothing here decides.
   *
   * @param array $values
   *   The `field_block` values.
   * @param string $langcode
   *   The element's language, for term labels.
   *
   * @return array
   *   `{id, plugin, provider, status, settings, view?}`, empty when the field
   *   is empty or the block no longer exists.
   */
  protected function blockDescriptor(array $values, string $langcode): array {
    $blockId = (string) ($values[0]['target_id'] ?? '');
    if ($blockId === '' || !$this->entityTypeManager->hasDefinition('block')) {
      return [];
    }
    try {
      $block = $this->entityTypeManager->getStorage('block')->load($blockId);
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('pagedesigner_export')->warning('Block @id could not be loaded: @message', ['@id' => $blockId, '@message' => $e->getMessage()]);
      return [];
    }
    if (!$block) {
      return ['id' => $blockId, 'missing' => TRUE];
    }
    $pluginId = (string) $block->getPluginId();
    $settings = (array) $block->get('settings');
    $descriptor = [
      'id' => $blockId,
      'plugin' => $pluginId,
      'provider' => (string) ($settings['provider'] ?? ''),
      'status' => (bool) $block->status(),
      'label' => (string) ($settings['label'] ?? ''),
      'label_display' => (bool) ($settings['label_display'] ?? FALSE),
      // The plugin's own scalar settings (a webform block's form id, a menu
      // block's menu); nested structures are the view's, described below.
      'settings' => array_filter($settings, static fn ($value, $key) => is_scalar($value) && !in_array($key, ['id', 'provider', 'label', 'label_display'], TRUE), ARRAY_FILTER_USE_BOTH),
    ];
    // `views_block:<view>-<display>`, and the derivatives other modules
    // build on it (`adaptable_views_block:<view>-<display>`).
    if (preg_match('/(?:^|_)views_block:(.+)$/', $pluginId, $match)) {
      [$viewId, $displayId] = array_pad(explode('-', $match[1], 2), 2, 'default');
      $view = $this->viewDisplayDescriptor($viewId, $displayId, $settings, $langcode);
      if ($view) {
        $descriptor['view'] = $view;
      }
    }
    return $descriptor;
  }

  /**
   * Display options the views `defaults` map resolves for one display.
   *
   * A display inherits every option group from the `default` display unless
   * its `defaults` map says `false` for that group (or it carries the group
   * without a `defaults` entry).
   */
  protected function resolvedDisplayOptions(array $displays, string $displayId): array {
    $default = (array) ($displays['default']['display_options'] ?? []);
    $own = (array) ($displays[$displayId]['display_options'] ?? []);
    $defaults = (array) ($own['defaults'] ?? []);
    $resolved = $default;
    foreach ($own as $key => $value) {
      if ($key === 'defaults') {
        continue;
      }
      $usesDefault = array_key_exists($key, $defaults) ? (bool) $defaults[$key] : FALSE;
      if (!$usesDefault) {
        $resolved[$key] = $value;
      }
    }
    foreach ($defaults as $key => $usesDefault) {
      if ($usesDefault === FALSE && !array_key_exists($key, $own)) {
        unset($resolved[$key]);
      }
    }
    return $resolved;
  }

  /**
   * A views block display, as data a consumer can decide a listing from.
   *
   * @return array
   *   `{id, label, status, display, base_table, base_entity_type,
   *   search_api_index, bundles, arguments[], filters[], sorts[], pager,
   *   items_per_page}`, or empty when the view does not exist.
   */
  protected function viewDisplayDescriptor(string $viewId, string $displayId, array $blockSettings, string $langcode): array {
    if (!$this->entityTypeManager->hasDefinition('view')) {
      return [];
    }
    try {
      $view = $this->entityTypeManager->getStorage('view')->load($viewId);
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('pagedesigner_export')->warning('View @id could not be loaded: @message', ['@id' => $viewId, '@message' => $e->getMessage()]);
      return [];
    }
    if (!$view) {
      return ['id' => $viewId, 'display' => $displayId, 'missing' => TRUE];
    }
    $displays = (array) $view->get('display');
    $options = $this->resolvedDisplayOptions($displays, $displayId);
    $baseTable = (string) $view->get('base_table');

    $bundles = [];
    $filters = [];
    foreach ((array) ($options['filters'] ?? []) as $filterId => $filter) {
      if (!is_array($filter)) {
        continue;
      }
      $pluginId = (string) ($filter['plugin_id'] ?? '');
      $field = (string) ($filter['field'] ?? $filterId);
      // The bundle filter says what the view lists; publication and
      // language filters say nothing a consumer decides on.
      if ($pluginId === 'bundle' || $field === 'type') {
        $bundles = array_values(array_map('strval', array_keys(array_filter((array) ($filter['value'] ?? [])))));
        continue;
      }
      if (in_array($field, ['status', 'langcode', 'default_langcode', 'status_extra'], TRUE)) {
        continue;
      }
      $value = $filter['value'] ?? NULL;
      $values = is_array($value)
        ? array_values(array_map('strval', array_filter($value, static fn ($item) => $item !== '' && $item !== NULL && $item !== FALSE && $item !== 'all')))
        : (($value === NULL || $value === '') ? [] : [(string) $value]);
      if (is_array($value) && array_keys($value) !== range(0, count($value) - 1) && count($values) === count($value)) {
        // A `{tid: tid}` map keys and values the same thing.
        $values = array_values(array_map('strval', array_keys($value)));
      }
      $row = [
        'id' => (string) $filterId,
        'field' => $field,
        'table' => (string) ($filter['table'] ?? ''),
        'plugin_id' => $pluginId,
        'operator' => (string) ($filter['operator'] ?? ''),
        'exposed' => (bool) ($filter['exposed'] ?? FALSE),
        'label' => (string) ($filter['expose']['label'] ?? ''),
        'identifier' => (string) ($filter['expose']['identifier'] ?? ''),
        'values' => $values,
      ];
      if ($pluginId === 'taxonomy_index_tid') {
        $row['vocabulary'] = (string) ($filter['vid'] ?? '');
        $row['terms'] = $this->termLabels($values, $langcode);
      }
      $filters[] = $row;
    }

    $arguments = [];
    foreach ((array) ($options['arguments'] ?? []) as $argumentId => $argument) {
      if (!is_array($argument)) {
        continue;
      }
      $arguments[] = [
        'id' => (string) $argumentId,
        'field' => (string) ($argument['field'] ?? $argumentId),
        'table' => (string) ($argument['table'] ?? ''),
        'plugin_id' => (string) ($argument['plugin_id'] ?? ''),
        'default_action' => (string) ($argument['default_action'] ?? ''),
        // `node`, `taxonomy_tid`, `current_user`, `query_parameter`, `fixed`
        // …: what stands in when the URL carries no argument. `node` means
        // "the page the block is on", which is what a contextual listing is.
        'default_argument_type' => (string) ($argument['default_argument_type'] ?? ''),
        'default_argument_options' => array_filter((array) ($argument['default_argument_options'] ?? []), 'is_scalar'),
        'validate' => (string) ($argument['validate']['type'] ?? ''),
      ];
    }

    $sorts = [];
    foreach ((array) ($options['sorts'] ?? []) as $sortId => $sort) {
      if (is_array($sort)) {
        $sorts[] = [
          'id' => (string) $sortId,
          'field' => (string) ($sort['field'] ?? $sortId),
          'order' => (string) ($sort['order'] ?? ''),
          'exposed' => (bool) ($sort['exposed'] ?? FALSE),
        ];
      }
    }

    $pager = (array) ($options['pager'] ?? []);
    $itemsPerPage = isset($pager['options']['items_per_page']) ? (int) $pager['options']['items_per_page'] : NULL;
    if (isset($blockSettings['items_per_page']) && $blockSettings['items_per_page'] !== 'none' && $blockSettings['items_per_page'] !== '') {
      // The placement may override the display's count.
      $itemsPerPage = (int) $blockSettings['items_per_page'];
    }

    $baseEntityType = NULL;
    if (str_starts_with($baseTable, 'search_api_index_')) {
      $baseEntityType = 'search_api_index';
    }
    elseif ($this->entityTypeManager->hasDefinition($entityTypeId = preg_replace('/_field_data$|_field_revision$/', '', $baseTable) ?? '')) {
      $baseEntityType = $entityTypeId;
    }

    return [
      'id' => $view->id(),
      'label' => (string) $view->label(),
      'status' => (bool) $view->status(),
      'display' => $displayId,
      'display_title' => (string) ($displays[$displayId]['display_title'] ?? ''),
      'block_description' => (string) ($options['block_description'] ?? ''),
      'base_table' => $baseTable,
      'base_entity_type' => $baseEntityType,
      'search_api_index' => str_starts_with($baseTable, 'search_api_index_') ? substr($baseTable, strlen('search_api_index_')) : NULL,
      'bundles' => $bundles,
      'arguments' => $arguments,
      'filters' => $filters,
      'sorts' => $sorts,
      'pager' => (string) ($pager['type'] ?? ''),
      'items_per_page' => $itemsPerPage,
      'offset' => (int) ($pager['options']['offset'] ?? 0),
    ];
  }

  /**
   * Term ids with their labels in the given language, missing ones skipped.
   */
  protected function termLabels(array $tids, string $langcode): array {
    $tids = array_values(array_filter(array_map('intval', $tids)));
    if (!$tids || !$this->entityTypeManager->hasDefinition('taxonomy_term')) {
      return [];
    }
    $labels = [];
    try {
      foreach ($this->entityTypeManager->getStorage('taxonomy_term')->loadMultiple($tids) as $term) {
        if ($term instanceof ContentEntityInterface && $term->hasTranslation($langcode)) {
          $term = $term->getTranslation($langcode);
        }
        $labels[] = [
          'tid' => (int) $term->id(),
          'uuid' => (string) $term->uuid(),
          'name' => (string) $term->label(),
          'vocabulary' => (string) $term->bundle(),
        ];
      }
    }
    catch (\Exception $e) {
      $this->loggerFactory->get('pagedesigner_export')->warning('Terms of a view filter could not be loaded: @message', ['@message' => $e->getMessage()]);
    }
    return $labels;
  }

  /**
   * Build a stable page tree export filename.
   *
   * @param string $entityTypeId
   *   Entity type ID.
   * @param string $entityId
   *   Entity ID.
   * @param string $fieldName
   *   Pagedesigner field name.
   * @param string $rootId
   *   Root element ID.
   * @param bool $includeField
   *   Include the field name in the filename.
   *
   * @return string
   *   Filename relative to pages/.
   */
  protected function buildPageExportFilename(string $entityTypeId, string $entityId, string $fieldName, string $rootId, bool $includeField): string {
    $parts = [$entityTypeId, $entityId];
    if ($includeField) {
      $parts[] = $fieldName;
    }
    $parts[] = 'root';
    $parts[] = $rootId;

    return preg_replace('/[^A-Za-z0-9_.-]+/', '-', implode('-', $parts)) . '.json';
  }

  /**
   * The site's configured front page (`system.site page.front`).
   *
   * @return array|null
   *   `{path, entity_type, entity_id}` — the configured path (an alias is
   *   resolved to its system path) and the entity it routes to when it is a
   *   content entity's canonical route; NULL when nothing is configured.
   */
  protected function frontPageSummary(): ?array {
    $configured = (string) ($this->configFactory->get('system.site')->get('page.front') ?? '');
    if ($configured === '' || $configured === '/node') {
      return NULL;
    }
    $path = $configured;
    try {
      $path = $this->aliasManager->getPathByAlias($configured, $this->languageManager->getDefaultLanguage()->getId());
    }
    catch (\Throwable) {
      // Keep the configured value.
    }
    $summary = ['path' => $path, 'entity_type' => NULL, 'entity_id' => NULL];
    if (preg_match('#^/([a-z_]+)/(\d+)$#', $path, $m)) {
      $summary['entity_type'] = $m[1];
      $summary['entity_id'] = (int) $m[2];
      return $summary;
    }
    try {
      $url = Url::fromUserInput($path);
      if ($url->isRouted() && preg_match('/^entity\.([a-z_]+)\.canonical$/', $url->getRouteName(), $m)) {
        $parameters = $url->getRouteParameters();
        $summary['entity_type'] = $m[1];
        $summary['entity_id'] = isset($parameters[$m[1]]) && is_numeric($parameters[$m[1]]) ? (int) $parameters[$m[1]] : $parameters[$m[1]] ?? NULL;
      }
    }
    catch (\Throwable) {
      // A route that is not an entity's canonical page: the path alone.
    }
    return $summary;
  }

  /**
   * Get a source entity path/alias for a language.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   Source entity translation.
   * @param string $langcode
   *   Language code.
   *
   * @return string|null
   *   Path or alias, if available.
   */
  protected function getEntityPath(ContentEntityInterface $entity, string $langcode): ?string {
    if ($entity->getEntityTypeId() === 'node') {
      // The path the language is served under — prefix included on a
      // prefixed site — so it equals what the site's own links carry and a
      // consumer needs no knowledge of the negotiation setup. The bare alias
      // stays the fallback when the URL generator is not available.
      try {
        $language = $this->languageManager->getLanguage($langcode);
        if ($language !== NULL) {
          $url = Url::fromRoute('entity.node.canonical', ['node' => $entity->id()], ['language' => $language]);
          $served = $url->toString();
          if (is_string($served) && $served !== '') {
            return $served;
          }
        }
      }
      catch (\Throwable) {
        // Fall back to the alias below.
      }
      return $this->aliasManager->getAliasByPath('/node/' . $entity->id(), $langcode);
    }

    try {
      if ($entity->hasLinkTemplate('canonical')) {
        return $entity->toUrl('canonical')->toString();
      }
    }
    catch (\Exception) {
      // Fall through to NULL for entities without usable canonical routes.
    }

    return NULL;
  }

  /**
   * Every host the site is known to answer to, request host first.
   *
   * An export is often taken on a preview environment whose host is not the
   * one editors link to. The configured sources of the site's own host names
   * are read: the request host, `trusted_host_patterns` entries that are a
   * literal host (a pattern with real regex syntax is skipped rather than
   * guessed), and the base URL a sitemap module is configured to publish.
   *
   * @return string[]
   *   Lower-case host names, de-duplicated, request host first.
   */
  protected function siteHosts(): array {
    $hosts = [];
    $add = static function (?string $value) use (&$hosts): void {
      $value = strtolower(trim((string) $value));
      if ($value === '') {
        return;
      }
      $host = str_contains($value, '://') ? (string) parse_url($value, PHP_URL_HOST) : $value;
      $host = trim($host, '.');
      if ($host !== '' && preg_match('/^[a-z0-9.-]+$/', $host) && !in_array($host, $hosts, TRUE)) {
        $hosts[] = $host;
      }
    };
    $add($this->getBaseUrl());
    foreach ((array) Settings::get('trusted_host_patterns', []) as $pattern) {
      $literal = $this->literalHostFromPattern((string) $pattern);
      if ($literal !== NULL) {
        $add($literal);
      }
    }
    foreach (['simple_sitemap.settings', 'xmlsitemap.settings'] as $configName) {
      $add((string) ($this->configFactory->get($configName)->get('base_url') ?? ''));
    }
    return $hosts;
  }

  /**
   * The host a `trusted_host_patterns` entry names, when it names one.
   *
   * @param string $pattern
   *   A pattern such as `^www\.example\.com$`.
   *
   * @return string|null
   *   The literal host, or NULL for a pattern with real regex syntax.
   */
  protected function literalHostFromPattern(string $pattern): ?string {
    $body = preg_replace('/^\^|\$$/', '', trim($pattern));
    $body = str_replace('\\.', '.', (string) $body);
    return preg_match('/^[A-Za-z0-9.-]+$/', $body) ? $body : NULL;
  }

  /**
   * Get the current request base URL when available.
   *
   * @return string|null
   *   Base URL or NULL.
   */
  protected function getBaseUrl(): ?string {
    try {
      $request = \Drupal::request();
      if ($request && $request->getHost()) {
        return $request->getSchemeAndHttpHost();
      }
    }
    catch (\Exception) {
      // CLI contexts may not have a meaningful request.
    }

    return NULL;
  }

  /**
   * Write a JSON file using the package JSON encoding contract.
   *
   * @param string $filePath
   *   Destination file path.
   * @param array $data
   *   Data to encode.
   *
   * @throws \Exception
   *   If encoding or writing fails.
   */
  protected function writeJsonFile(string $filePath, array $data): void {
    $directory = dirname($filePath);
    if (!is_dir($directory) && !mkdir($directory, 0775, TRUE) && !is_dir($directory)) {
      throw new \Exception("Failed to create directory: {$directory}");
    }

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === FALSE) {
      throw new \Exception('JSON encoding failed: ' . json_last_error_msg());
    }

    if (file_put_contents($filePath, $json . "\n") === FALSE) {
      throw new \Exception("Failed to write file: {$filePath}");
    }
  }

  /**
   * Export a single element translation.
   *
   * @param \Drupal\pagedesigner\Entity\Element $element
   *   The element translation to export.
   * @param bool $sanitizeLocalUrls
   *   Whether absolute local URLs should be converted to relative paths.
   *
   * @return array
   *   The element data.
   */
  protected function exportTranslation(Element $element, bool $sanitizeLocalUrls = TRUE): array {
    $data = [
      'type' => $element->bundle(),
      'name' => $element->get('name')->value,
      'status' => (bool) $element->get('status')->value,
      'langcode' => $element->language()->getId(),
    ];

    // Export base structure fields explicitly, including empty values.
    if ($element->hasField('container')) {
      $data['container'] = $element->get('container')->target_id ?? NULL;
    }
    if ($element->hasField('parent')) {
      $data['parent'] = $element->get('parent')->target_id ?? NULL;
    }

    // Export all configurable fields.
    $fieldDefinitions = $element->getFieldDefinitions();
    $skipFields = [
      'id',
      'vid',
      'uuid',
      'type',
      'user_id',
      'name',
      'status',
      'created',
      'changed',
      'revision_translation_affected',
      'entity',
      'container',
      'parent',
      'children',
      'deleted',
      'default_langcode',
      'content_translation_source',
      'content_translation_outdated',
      'content_translation_uid',
      'content_translation_created',
      'content_translation_changed',
      'langcode',
    ];

    foreach ($fieldDefinitions as $fieldName => $definition) {
      if (in_array($fieldName, $skipFields)) {
        continue;
      }

      if ($element->hasField($fieldName)) {
        $values = $element->get($fieldName)->getValue();
        if (!empty($values)) {
          $values = $this->enrichReferenceFieldValues($values, $definition, $element->language()->getId(), $sanitizeLocalUrls);
          if ($sanitizeLocalUrls) {
            $values = $this->sanitizeFieldValues($values);
          }
          $data['fields'][$fieldName] = $values;
        }
      }
    }

    // Media an editor linked from the element's text or link fields by
    // route (`/de/media/12`) rather than placed in a media field: resolved
    // here, where the media entity is at hand (schema 0.17.0).
    $linkedMedia = $this->linkedMediaIn($data['fields'] ?? [], $element->language()->getId(), $sanitizeLocalUrls);
    if ($linkedMedia) {
      $data['linked_media'] = $linkedMedia;
    }

    // A placed block was only an id to the consumer; resolved here to what
    // the block IS (schema 0.18.0): for a views block, the display's base
    // entity, its contextual arguments, filters and pager.
    $block = $this->blockDescriptor($data['fields']['field_block'] ?? [], $element->language()->getId());
    if ($block) {
      $data['block'] = $block;
    }

    // Export children references.
    if ($element->hasField('children')) {
      $childrenValues = $element->get('children')->getValue();
      $data['children'] = array_map(static function ($item) {
        return [
          'target_id' => $item['target_id'],
        ];
      }, $childrenValues ?? []);
    }

    return $data;
  }

  /**
   * Media linked by route from an element's field values.
   *
   * A document is as often linked from a text (`<a href="/de/media/12">`) or
   * a link field (`internal:/media/12`, `entity:media/12`) as placed in a
   * media field. The route names the media only; a consumer that resolves
   * `/media/<id>` to the file has to do it here, where the entity is.
   * Relative routes and routes on one of the site's own hosts count; a
   * route on another site is another site's media.
   *
   * @param array $fields
   *   The element's exported field values.
   * @param string $langcode
   *   The element's language, for the media translation.
   * @param bool $sanitizeLocalUrls
   *   Whether local generated file URLs should be sanitized.
   *
   * @return array
   *   One entry per linked route: `href` as found, `media_id`, the media's
   *   `referenced_entity` metadata, and the payload file's `url`, `filename`
   *   and `mime_type`. Empty when nothing links a media.
   */
  protected function linkedMediaIn(array $fields, string $langcode, bool $sanitizeLocalUrls): array {
    $hrefs = [];
    $this->collectLinkTargets($fields, $hrefs);
    if (!$hrefs) {
      return [];
    }
    $storage = $this->entityTypeManager->getStorage('media');
    $linked = [];
    foreach (array_unique($hrefs) as $href) {
      $mediaId = $this->mediaIdFromRoute($href);
      if ($mediaId === NULL) {
        continue;
      }
      $media = $storage->load($mediaId);
      if (!$media instanceof ContentEntityInterface) {
        continue;
      }
      if ($media->hasTranslation($langcode)) {
        $media = $media->getTranslation($langcode);
      }
      $metadata = $this->buildMediaReferenceMetadata($media, $sanitizeLocalUrls);
      $entry = [
        'href' => $href,
        'media_id' => $mediaId,
        'referenced_entity' => $metadata,
      ];
      $payloadFile = $this->pickMediaPayloadFile($metadata);
      if ($payloadFile) {
        $entry['filename'] = $payloadFile['filename'] ?? NULL;
        $entry['url'] = $payloadFile['url'] ?? NULL;
        $entry['sourceUrl'] = $payloadFile['url'] ?? NULL;
        $entry['mime_type'] = $payloadFile['mime_type'] ?? NULL;
      }
      $linked[] = $entry;
    }
    return $linked;
  }

  /**
   * Every link target in exported field values: hrefs in markup, link uris.
   *
   * @param mixed $value
   *   A field value tree.
   * @param array $hrefs
   *   Collected targets, appended to.
   */
  protected function collectLinkTargets(mixed $value, array &$hrefs): void {
    if (is_array($value)) {
      foreach ($value as $key => $item) {
        if ($key === 'uri' && is_string($item) && $item !== '') {
          $hrefs[] = $item;
        }
        else {
          $this->collectLinkTargets($item, $hrefs);
        }
      }
      return;
    }
    if (is_string($value) && str_contains($value, 'media')) {
      if (preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $value, $matches)) {
        foreach ($matches[1] as $href) {
          $hrefs[] = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
        }
      }
    }
  }

  /**
   * The media id a link target routes to, or NULL when it is no media route.
   *
   * Accepts `entity:media/12`, `internal:/media/12`, `/media/12`,
   * `/de/media/12` and the same paths under one of the site's hosts; a
   * trailing `/edit`, query or fragment does not change the media.
   *
   * @param string $target
   *   A link target as stored or written.
   *
   * @return int|null
   *   The media id, or NULL.
   */
  protected function mediaIdFromRoute(string $target): ?int {
    $target = trim($target);
    if (preg_match('#^entity:media/(\d+)$#', $target, $m)) {
      return (int) $m[1];
    }
    if (str_starts_with($target, 'internal:')) {
      $target = substr($target, strlen('internal:'));
    }
    $parts = parse_url($target);
    if ($parts === FALSE || empty($parts['path'])) {
      return NULL;
    }
    if (!empty($parts['host'])) {
      $host = strtolower($parts['host']);
      $own = array_map('strtolower', $this->siteHosts());
      $base = parse_url((string) $this->getBaseUrl(), PHP_URL_HOST);
      if ($base) {
        $own[] = strtolower($base);
      }
      $strip = static fn(string $h): string => preg_replace('/^www\./', '', $h);
      if (!in_array($strip($host), array_map($strip, $own), TRUE)) {
        return NULL;
      }
    }
    if (preg_match('#^/(?:[a-z]{2,3}(?:-[a-z]{2,4})?/)?media/(\d+)(?:/|$)#i', $parts['path'], $m)) {
      return (int) $m[1];
    }
    return NULL;
  }

  /**
   * Collect all element IDs in a language-specific tree.
   *
   * @param \Drupal\pagedesigner\Entity\Element $element
   *   The root element.
   * @param string $langcode
   *   The language code to traverse.
   * @param array $visited
   *   Internal visited map to avoid loops.
   *
   * @return array
   *   Array of element IDs in the tree.
   */
  protected function collectElementIds(Element $element, string $langcode, array &$visited = []): array {
    // Always traverse the language-specific tree when translation exists.
    if ($element->hasTranslation($langcode)) {
      $element = $element->getTranslation($langcode);
    }

    $id = (int) $element->id();
    if (isset($visited[$id])) {
      return [];
    }
    $visited[$id] = TRUE;

    $ids = [$id];

    if ($element->hasField('children')) {
      foreach ($element->get('children') as $childRef) {
        if (!$childRef->entity) {
          continue;
        }
        $ids = array_merge($ids, $this->collectElementIds($childRef->entity, $langcode, $visited));
      }
    }

    // Also collect every other element an element references: its styles
    // (`field_styles`) and the elements that hold its payload outside the
    // children tree — a gallery's `field_gallery` points at a
    // `gallery_gallery` element whose `gallery_item` children carry the
    // images. Missing these exports a gallery without a single picture.
    // `container` and `parent` point back up the tree and are not followed.
    foreach ($element->getFieldDefinitions() as $fieldName => $definition) {
      if (in_array($fieldName, ['children', 'container', 'parent'], TRUE)
        || $definition->getType() !== 'entity_reference'
        || $definition->getSetting('target_type') !== 'pagedesigner_element') {
        continue;
      }
      foreach ($element->get($fieldName) as $reference) {
        if (!$reference->entity) {
          continue;
        }
        $ids = array_merge($ids, $this->collectElementIds($reference->entity, $langcode, $visited));
      }
    }

    return $ids;
  }

  /**
   * Add referenced media/file metadata to exported field payload values.
   *
   * The standalone migration runner needs downloadable source URLs for the
   * Drupal Migrate file/media stages. Pagedesigner fields often only store a
   * media target_id, so enrich these raw field values while keeping the source
   * item shape and target_id intact.
   *
   * @param array $values
   *   Raw field item values.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $definition
   *   Field definition.
   * @param string $langcode
   *   Current export language.
   * @param bool $sanitizeLocalUrls
   *   Whether local generated file URLs should be sanitized.
   *
   * @return array
   *   Enriched field item values.
   */
  protected function enrichReferenceFieldValues(array $values, FieldDefinitionInterface $definition, string $langcode, bool $sanitizeLocalUrls): array {
    $targetType = (string) $definition->getSetting('target_type');
    if (!in_array($targetType, ['media', 'file'], TRUE)) {
      return $values;
    }

    foreach ($values as $delta => $item) {
      if (!is_array($item) || empty($item['target_id'])) {
        continue;
      }

      $referencedEntity = $this->entityTypeManager->getStorage($targetType)->load($item['target_id']);
      if (!$referencedEntity instanceof ContentEntityInterface) {
        continue;
      }
      if ($referencedEntity->hasTranslation($langcode)) {
        $referencedEntity = $referencedEntity->getTranslation($langcode);
      }

      $metadata = $targetType === 'file'
        ? $this->buildFileReferenceMetadata($referencedEntity, NULL, $sanitizeLocalUrls)
        : $this->buildMediaReferenceMetadata($referencedEntity, $sanitizeLocalUrls);

      if (!$metadata) {
        continue;
      }

      $values[$delta]['referenced_entity'] = $metadata;
      $payloadFile = $this->pickMediaPayloadFile($metadata);
      if ($payloadFile) {
        $firstFile = $payloadFile;
        $values[$delta]['file_target_id'] = $firstFile['target_id'] ?? NULL;
        $values[$delta]['filename'] = $firstFile['filename'] ?? NULL;
        $values[$delta]['uri'] = $firstFile['uri'] ?? NULL;
        $values[$delta]['url'] = $firstFile['url'] ?? NULL;
        $values[$delta]['sourceUrl'] = $firstFile['url'] ?? NULL;
        $values[$delta]['mime_type'] = $firstFile['mime_type'] ?? NULL;
      }
      elseif ($targetType === 'file') {
        $values[$delta]['filename'] = $metadata['filename'] ?? NULL;
        $values[$delta]['uri'] = $metadata['uri'] ?? NULL;
        $values[$delta]['url'] = $metadata['url'] ?? NULL;
        $values[$delta]['sourceUrl'] = $metadata['url'] ?? NULL;
        $values[$delta]['mime_type'] = $metadata['mime_type'] ?? NULL;
      }
    }

    return $values;
  }

  /**
   * Build metadata for a referenced media entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $media
   *   Referenced media entity.
   * @param bool $sanitizeLocalUrls
   *   Whether local generated file URLs should be sanitized.
   *
   * @return array
   *   Media metadata with nested file references.
   */
  protected function buildMediaReferenceMetadata(ContentEntityInterface $media, bool $sanitizeLocalUrls): array {
    $files = [];
    foreach ($media->getFieldDefinitions() as $fieldName => $definition) {
      if (!$media->hasField($fieldName) || $media->get($fieldName)->isEmpty()) {
        continue;
      }

      $fieldType = $definition->getType();
      $targetType = (string) $definition->getSetting('target_type');
      if (!in_array($fieldType, ['image', 'file'], TRUE) && $targetType !== 'file') {
        continue;
      }

      foreach ($media->get($fieldName) as $item) {
        if (empty($item->target_id) || empty($item->entity) || !$item->entity instanceof ContentEntityInterface) {
          continue;
        }

        $fileMetadata = $this->buildFileReferenceMetadata($item->entity, $fieldName, $sanitizeLocalUrls);
        if ($fileMetadata) {
          $files[] = $fileMetadata + [
            'field_name' => $fieldName,
            'alt' => isset($item->alt) ? (string) $item->alt : '',
            'title' => isset($item->title) ? (string) $item->title : '',
          ];
        }
      }
    }

    return [
      'entity_type' => $media->getEntityTypeId(),
      'id' => is_numeric($media->id()) ? (int) $media->id() : $media->id(),
      'uuid' => method_exists($media, 'uuid') ? $media->uuid() : NULL,
      'bundle' => $media->bundle(),
      'label' => $media->label(),
      'langcode' => $media->language()->getId(),
      // `files` is field-definition ordered, so `thumbnail` — Drupal's
      // generated preview — can precede the media's real payload. Naming the
      // source field lets a consumer pick the file the media actually is.
      'source_field' => $this->getMediaSourceFieldName($media),
      'source_value' => $this->getMediaSourceValue($media),
      'files' => $files,
      'terms' => $this->mediaTerms($media),
    ];
  }

  /**
   * The taxonomy terms a media entity is tagged with.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $media
   *   Referenced media entity.
   *
   * @return array
   *   One entry per referenced term, in field order: `field` (the media
   *   field), `vocabulary`, `tid`, `uuid` and `name` (in the media's
   *   language when the term has that translation).
   */
  protected function mediaTerms(ContentEntityInterface $media): array {
    $terms = [];
    $langcode = $media->language()->getId();
    foreach ($media->getFieldDefinitions() as $fieldName => $definition) {
      if ($definition->getType() !== 'entity_reference'
        || (string) $definition->getSetting('target_type') !== 'taxonomy_term'
        || $media->get($fieldName)->isEmpty()) {
        continue;
      }
      foreach ($media->get($fieldName) as $item) {
        $term = $item->entity;
        if (!$term instanceof ContentEntityInterface) {
          continue;
        }
        if ($term instanceof TranslatableInterface && $term->hasTranslation($langcode)) {
          $term = $term->getTranslation($langcode);
        }
        $terms[] = [
          'field' => $fieldName,
          'vocabulary' => $term->bundle(),
          'tid' => (int) $term->id(),
          'uuid' => $term->uuid(),
          'name' => (string) $term->label(),
        ];
      }
    }
    return $terms;
  }

  /**
   * The file a media entity actually carries, not its generated thumbnail.
   *
   * @param array $metadata
   *   Media reference metadata from buildMediaReferenceMetadata().
   *
   * @return array|null
   *   The payload file entry, or NULL when the media carries no file.
   */
  protected function pickMediaPayloadFile(array $metadata): ?array {
    $files = array_values(array_filter($metadata['files'] ?? [], 'is_array'));
    if (!$files) {
      return NULL;
    }
    $sourceField = (string) ($metadata['source_field'] ?? '');
    if ($sourceField !== '') {
      foreach ($files as $file) {
        if (($file['field_name'] ?? '') === $sourceField) {
          return $file;
        }
      }
    }
    foreach ($files as $file) {
      if (($file['field_name'] ?? '') !== 'thumbnail') {
        return $file;
      }
    }
    return $files[0];
  }

  /**
   * The value a non-file media source holds (an oEmbed URL, embed code).
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $media
   *   The media entity.
   *
   * @return string|null
   *   The source field's main value when that field is not a file or image
   *   field; NULL for file-backed media or when it cannot be resolved.
   */
  protected function getMediaSourceValue(ContentEntityInterface $media): ?string {
    $sourceField = $this->getMediaSourceFieldName($media);
    if ($sourceField === '' || !$media->hasField($sourceField) || $media->get($sourceField)->isEmpty()) {
      return NULL;
    }
    $definition = $media->get($sourceField)->getFieldDefinition();
    if (in_array($definition->getType(), ['image', 'file'], TRUE) || (string) $definition->getSetting('target_type') === 'file') {
      return NULL;
    }
    $item = $media->get($sourceField)->first();
    $property = $item ? $item->mainPropertyName() : NULL;
    $value = ($item && $property) ? $item->get($property)->getValue() : NULL;
    return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : NULL;
  }

  /**
   * The field a media type stores its actual file in.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $media
   *   The media entity.
   *
   * @return string
   *   The source field name, or '' when it cannot be resolved.
   */
  protected function getMediaSourceFieldName(ContentEntityInterface $media): string {
    if (!method_exists($media, 'getSource')) {
      return '';
    }
    try {
      $configuration = $media->getSource()->getConfiguration();
      return (string) ($configuration['source_field'] ?? '');
    }
    catch (\Throwable $exception) {
      return '';
    }
  }

  /**
   * Build metadata for a referenced file entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $file
   *   Referenced file entity.
   * @param string|null $fieldName
   *   Parent media/source field name, if available.
   * @param bool $sanitizeLocalUrls
   *   Whether local generated file URLs should be sanitized.
   *
   * @return array
   *   File metadata.
   */
  protected function buildFileReferenceMetadata(ContentEntityInterface $file, ?string $fieldName, bool $sanitizeLocalUrls): array {
    $uri = method_exists($file, 'getFileUri') ? $file->getFileUri() : ($file->hasField('uri') ? $file->get('uri')->value : NULL);
    $url = $uri ? $this->fileUrlGenerator->generateAbsoluteString($uri) : NULL;
    if ($url && $sanitizeLocalUrls) {
      $url = $this->sanitizeLocalUrl($url);
    }

    return [
      'entity_type' => $file->getEntityTypeId(),
      'field_name' => $fieldName,
      'target_id' => is_numeric($file->id()) ? (int) $file->id() : $file->id(),
      'uuid' => method_exists($file, 'uuid') ? $file->uuid() : NULL,
      'filename' => method_exists($file, 'getFilename') ? $file->getFilename() : $file->label(),
      'uri' => $uri,
      'url' => $url,
      'mime_type' => method_exists($file, 'getMimeType') ? $file->getMimeType() : NULL,
      'filesize' => method_exists($file, 'getSize') ? (int) $file->getSize() : NULL,
    ];
  }

  /**
   * Recursively sanitize field payload values.
   *
   * @param mixed $value
   *   The value to sanitize.
   *
   * @return mixed
   *   Sanitized value.
   */
  protected function sanitizeFieldValues(mixed $value): mixed {
    if (is_array($value)) {
      $sanitized = [];
      foreach ($value as $key => $item) {
        $sanitized[$key] = $this->sanitizeFieldValues($item);
      }

      if (isset($sanitized['attributes']) && is_array($sanitized['attributes']) && isset($sanitized['attributes']['href']) && is_string($sanitized['attributes']['href'])) {
        $sanitized['attributes']['href'] = $this->sanitizeLocalUrl($sanitized['attributes']['href']);
      }

      return $sanitized;
    }

    return $value;
  }

  /**
   * Convert absolute local URL to relative path.
   *
   * @param string $url
   *   The URL to sanitize.
   *
   * @return string
   *   The sanitized URL.
   */
  protected function sanitizeLocalUrl(string $url): string {
    $parts = parse_url($url);
    if ($parts === FALSE || empty($parts['host'])) {
      return $url;
    }

    $host = strtolower($parts['host']);
    $isLocalHost = $host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.ddev.site');
    if (!$isLocalHost) {
      return $url;
    }

    $path = $parts['path'] ?? '/';
    $query = isset($parts['query']) ? '?' . $parts['query'] : '';
    $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
    return $path . $query . $fragment;
  }

}
