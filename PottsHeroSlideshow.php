<?php

/**
 * Potts Hero Slideshow for webtrees 2.2.
 *
 * A full-width homepage hero block with administrator-managed images.
 */

declare(strict_types=1);

namespace PottsHeroSlideshow;

use Fig\Http\Message\StatusCodeInterface;
use Fisharebest\Localization\Translation;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Media;
use Fisharebest\Webtrees\MediaFile;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Services\TreeService;
use RuntimeException;
use Fisharebest\Webtrees\Http\Exceptions\HttpAccessDeniedException;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\AbstractModule;
use Fisharebest\Webtrees\Module\ModuleBlockInterface;
use Fisharebest\Webtrees\Module\ModuleBlockTrait;
use Fisharebest\Webtrees\Module\ModuleConfigInterface;
use Fisharebest\Webtrees\Module\ModuleConfigTrait;
use Fisharebest\Webtrees\Module\ModuleCustomInterface;
use Fisharebest\Webtrees\Module\ModuleCustomTrait;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Validator;
use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Webtrees;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

use function array_key_exists;
use function array_values;
use function basename;
use function bin2hex;
use function dirname;
use function file_exists;
use function file_get_contents;
use function filesize;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_readable;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function max;
use function mime_content_type;
use function mkdir;
use function pathinfo;
use function preg_replace;
use function random_bytes;
use function redirect;
use function route;
use function scandir;
use function strtolower;
use function trim;
use function unlink;
use function usort;
use function view;

use const JSON_HEX_AMP;
use const JSON_HEX_APOS;
use const JSON_HEX_QUOT;
use const JSON_HEX_TAG;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

final class PottsHeroSlideshow extends AbstractModule implements ModuleCustomInterface, ModuleConfigInterface, ModuleBlockInterface
{
    use ModuleCustomTrait;
    use ModuleConfigTrait;
    use ModuleBlockTrait;

    private const CUSTOM_VERSION = '1.1.0-beta.7';
    private const LATEST_VERSION_URL = 'https://raw.githubusercontent.com/PottsNet/potts-hero-slideshow/main/latest-version.txt';

    /** @var array<string,string> */
    private const DEFAULTS = [
        'ENABLED'        => '1',
        'LAYOUT'         => 'classic',
        'KICKER'         => 'Family history since 1994',
        'TITLE'          => 'Welcome to OurFamily',
        'SUBTITLE'       => 'A living archive of our family’s people, places, records and stories — shared online for more than thirty years.',
        'BUTTON_1_TEXT'  => 'Explore the tree',
        'BUTTON_1_URL'   => '/tree/OurFamily',
        'BUTTON_2_TEXT'  => 'Read family books',
        'BUTTON_2_URL'   => '/tree/OurFamily/books',
        'SHOW_BUTTON_1'  => '1',
        'SHOW_BUTTON_2'  => '1',
        'INTERVAL'       => '7000',
        'TRANSITION_SPEED' => '1150',
        'DOTS'           => '1',
        'RANDOM_START'   => '0',
        'IMAGE_FIT'      => 'contain',
        'FRAME_STYLE'    => 'vintage',
        'COLOUR_MODE'    => 'soft',
        'PALETTE'        => 'auto',
        'TRANSITION'     => 'zoom',
        'CAPTION_STYLE'  => 'below',
        'CAPTION_OFFSET' => '20',
        'SLIDES_JSON'    => '[]',
    ];

    /** @var array<string,string> */
    private const IMAGE_MIME_TYPES = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
    ];

    public function title(): string
    {
        return I18N::translate('Potts Hero Slideshow');
    }

    public function description(): string
    {
        return I18N::translate('A standalone, theme-aware homepage hero banner with a family photo slideshow.');
    }

    public function isEnabledByDefault(): bool
    {
        return false;
    }

    public function customModuleVersion(): string
    {
        return self::CUSTOM_VERSION;
    }

    public function customModuleLatestVersion(): string
    {
        return self::CUSTOM_VERSION;
    }

    public function customModuleLatestVersionUrl(): string
    {
        return self::LATEST_VERSION_URL;
    }

    public function customModuleAuthorName(): string
    {
        return 'Jason Potts';
    }

    public function customModuleSupportUrl(): string
    {
        return 'https://github.com/PottsNet/potts-hero-slideshow/issues';
    }

    /** @return array<string,string> */
    public function customTranslations(string $language): array
    {
        $file = $this->resourcesFolder() . 'lang/' . $language . '.mo';

        return file_exists($file) ? (new Translation($file))->asArray() : [];
    }

    public function resourcesFolder(): string
    {
        return __DIR__ . '/resources/';
    }

    public function boot(): void
    {
        // Register views during module boot only. Do not call assetUrl() here.
        // In webtrees 2.2 the request object is not available during module boot,
        // and assetUrl() can trigger route generation too early.
        View::registerNamespace('potts-hero-slideshow', $this->resourcesFolder() . 'views/');
    }


    private function pushAssets(): void
    {
        $css = $this->resourcesFolder() . 'css/hero.css';
        $js  = $this->resourcesFolder() . 'js/hero.js';

        if (is_file($css) && is_readable($css)) {
            View::pushunique('styles');
            echo '<style id="potts-hero-slideshow-css">' . file_get_contents($css) . '</style>';
            View::endpushunique();
        }

        if (is_file($js) && is_readable($js)) {
            View::pushunique('javascript');
            echo '<script id="potts-hero-slideshow-js">' . file_get_contents($js) . '</script>';
            View::endpushunique();
        }
    }

    public function defaultBlockTitle(): string
    {
        return $this->title();
    }

    public function defaultBlockOrder(): int
    {
        return 5;
    }

    public function isUserBlock(): bool
    {
        return false;
    }

    public function isTreeBlock(): bool
    {
        return true;
    }

    public function loadAjax(): bool
    {
        return false;
    }

    /**
     * @param array<string,string> $config
     */
    public function getBlock(Tree $tree, int $block_id, string $context, array $config = []): string
    {
        if ($this->accessLevel($tree, ModuleBlockInterface::class) < Auth::accessLevel($tree)) {
            return '';
        }
        $this->pushAssets();

        $settings = $this->settings($tree);

        if ($settings['ENABLED'] !== '1') {
            return '';
        }

        $slides = array_values(array_filter($this->slides($tree), static fn (array $slide): bool => $slide['enabled'] === '1'));

        $content = view('potts-hero-slideshow::block/hero', [
            'settings' => $settings,
            'slides'   => $slides,
        ]);

        if ($context !== self::CONTEXT_EMBED) {
            return view('modules/block-template', [
                'block'      => Str::kebab($this->name()),
                'id'         => $block_id,
                'config_url' => $this->configUrl($tree, $context, $block_id),
                'title'      => $this->title(),
                'content'    => $content,
            ]);
        }

        return $content;
    }

    public function hasBlockConfig(): bool
    {
        return false;
    }

    public function getAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdministrator($request);
        $trees = $this->accessibleTrees();
        if ($trees === []) {
            throw new HttpNotFoundException();
        }
        $id = Validator::queryParams($request)->integer('tree_id', $trees[0]->id());
        $tree = $this->treeById($id, $trees);
        $this->layout = Webtrees::LAYOUT_ADMINISTRATION;
        $user = Validator::attributes($request)->user();
        $selected_xref = Validator::queryParams($request)->isXref()->string('media_xref', '');
        $selected_media = $selected_xref !== '' ? $this->accessibleMedia($tree, $selected_xref, $user) : null;
        $media_files = $selected_media !== null ? $this->eligibleMediaFiles($selected_media, $user) : [];

        View::registerNamespace('potts-hero-slideshow', $this->resourcesFolder() . 'views/');
        $this->pushAssets();

        return $this->viewResponse('potts-hero-slideshow::admin/settings', [
            'title'          => I18N::translate('Potts Hero Slideshow settings'),
            'action_url'     => route('module', [
                'module' => $this->name(),
                'action' => 'Admin',
            ]),
            'tree_id'            => $tree->id(),
            'tree_title'         => $tree->title(),
            'tree_choices'       => array_map(fn (Tree $item): array => [
                'id' => $item->id(),
                'title' => $item->title(),
                'url' => $this->adminUrl($item),
            ], $trees),
            'can_migrate'        => !$this->configured($tree) && $this->hasLegacySettings() && $this->getPreference('LEGACY_ADOPTED_TREE_ID') === '',
            'settings'           => $this->settings($tree),
            'slides'             => $this->slides($tree, true, $user),
            'tree'               => $tree,
            'selected_media'     => $selected_media,
            'media_files'        => $media_files,
            'linked'             => Validator::queryParams($request)->boolean('linked', false),
            'layout_choices'     => $this->layoutChoices(),
            'fit_choices'        => $this->fitChoices(),
            'frame_choices'      => $this->frameChoices(),
            'colour_choices'     => $this->colourChoices(),
            'palette_choices'    => $this->paletteChoices(),
            'transition_choices' => $this->transitionChoices(),
            'caption_choices'    => $this->captionChoices(),
            'start_choices'      => $this->startChoices(),
            'focal_choices'      => $this->focalChoices(),
            'saved'          => Validator::queryParams($request)->boolean('saved', false),
            'uploaded'       => Validator::queryParams($request)->boolean('uploaded', false),
            'deleted'        => Validator::queryParams($request)->boolean('deleted', false),
            'error'          => Validator::queryParams($request)->string('error', ''),
            'version'        => $this->customModuleVersion(),
        ]);
    }

    public function postAdminAction(ServerRequestInterface $request): ResponseInterface
    {
        $this->assertAdministrator($request);

        $parsed = $request->getParsedBody();
        $data   = is_array($parsed) ? $parsed : [];
        $tree = $this->treeById(Validator::parsedBody($request)->integer('tree_id', 0), $this->accessibleTrees());
        $task = isset($data['task']) && is_string($data['task']) ? $data['task'] : 'save';

        if ($task === 'add_media') {
            $user = Validator::attributes($request)->user();
            $xref = Validator::parsedBody($request)->isXref()->string('hero_media_xref', '');
            $fact_id = Validator::parsedBody($request)->string('hero_media_fact_id', '');
            $media = $xref !== '' ? $this->accessibleMedia($tree, $xref, $user) : null;
            $files = $media !== null ? $this->eligibleMediaFiles($media, $user) : [];
            if ($files === []) {
                return redirect($this->adminUrl($tree, ['error' => I18N::translate('Choose an accessible local image from this family tree. Pending changes, remote images and non-image files cannot be used.')]));
            }

            // Choose the file explicitly when the media object contains more than one.
            if ($fact_id === '' && count($files) > 1) {
                return redirect($this->adminUrl($tree, ['media_xref' => $xref]));
            }
            $file = $fact_id === '' ? reset($files) : ($files[$fact_id] ?? null);
            if (!$file instanceof MediaFile) {
                return redirect($this->adminUrl($tree, ['media_xref' => $xref, 'error' => I18N::translate('That image is no longer available. Please select it again.')]));
            }
            if (!$this->addMediaSlide($tree, $file)) {
                return redirect($this->adminUrl($tree, ['error' => I18N::translate('This image is already in the slideshow.')]));
            }
            return redirect($this->adminUrl($tree, ['linked' => '1']));
        }

        if ($task === 'migrate_legacy') {
            if (($data['confirm_legacy_tree'] ?? '') !== (string) $tree->id()) {
                throw new HttpAccessDeniedException();
            }
            try {
                $this->migrateLegacy($tree);
            } catch (RuntimeException|\JsonException|\ErrorException $exception) {
                return redirect($this->adminUrl($tree, ['error' => I18N::translate('The existing slideshow could not be copied safely. Original settings and images have been retained. Check the data directory and try again.')]));
            }

            return redirect($this->adminUrl($tree, ['saved' => '1']));
        }

        if (isset($data['delete_slide']) && is_string($data['delete_slide']) && $data['delete_slide'] !== '') {
            $this->deleteSlide($tree, $data['delete_slide']);

            return redirect($this->adminUrl($tree, ['deleted' => '1']));
        }

        if ($task === 'reset') {
            foreach ($this->defaultsForTree($tree) as $key => $value) {
                if ($key !== 'SLIDES_JSON') {
                    $this->setTreePreference($tree, $key, $value);
                }
            }
            $this->setTreePreference($tree, 'CONFIGURED', '1');

            return redirect($this->adminUrl($tree, ['saved' => '1']));
        }

        $this->saveSettings($tree, $data);
        $this->saveSlides($tree, $data);
        $this->setTreePreference($tree, 'CONFIGURED', '1');

        $uploaded = $this->handleUploads($tree, $request);

        return redirect($this->adminUrl($tree, [$uploaded ? 'uploaded' : 'saved' => '1']));
    }

    public function getImageAction(ServerRequestInterface $request): ResponseInterface
    {
        $tree = $this->treeById(Validator::queryParams($request)->integer('tree_id', 0), $this->accessibleTrees());
        $user = Validator::attributes($request)->user();
        $admin = Auth::isAdmin($user);

        if (!$admin && $this->accessLevel($tree, ModuleBlockInterface::class) < Auth::accessLevel($tree, $user)) {
            throw new HttpNotFoundException();
        }

        $file = Validator::queryParams($request)->string('file', '');
        if ($this->isMediaSlideId($file)) {
            $reference = $this->resolveMediaSlide($tree, $file, $user, $admin);
            $image_factory = Registry::imageFactory();
            // Fixed bounds prevent arbitrary resizing. Let webtrees apply the
            // current viewer's watermark and serve the derivative, never the original.
            $response = $image_factory->mediaFileThumbnailResponse($reference, 1600, 1000, 'contain', $image_factory->thumbnailNeedsWatermark($reference, $user));
            if (!in_array($response->getHeaderLine('content-type'), self::IMAGE_MIME_TYPES, true) ||
                $response->hasHeader('x-thumbnail-exception')) {
                throw new HttpNotFoundException();
            }

            return $response->withHeader('cache-control', 'private, no-store')
                ->withHeader('x-content-type-options', 'nosniff');
        }

        $path = $this->resolveImagePath($tree, $file, $admin);
        $content = file_get_contents($path);

        if ($content === false) {
            throw new HttpNotFoundException();
        }

        return Registry::responseFactory()->response($content, StatusCodeInterface::STATUS_OK, [
            'content-type'   => self::IMAGE_MIME_TYPES[strtolower((string) pathinfo($file, PATHINFO_EXTENSION))],
            'content-length' => (string) strlen($content),
            'cache-control'  => 'private, no-store',
            'x-content-type-options' => 'nosniff',
        ]);
    }

    /** @return array<int,Tree> Only trees accessible to the authenticated webtrees user. */
    private function accessibleTrees(): array
    {
        return Registry::container()->get(TreeService::class)->all()->values()->all();
    }

    /** @param array<int,Tree> $trees */
    private function treeById(int $id, array $trees): Tree
    {
        foreach ($trees as $tree) {
            if ($tree->id() === $id) {
                return $tree;
            }
        }
        throw new HttpNotFoundException();
    }

    private function adminUrl(Tree $tree, array $params = []): string
    {
        return route('module', [
            'module' => $this->name(),
            'action' => 'Admin',
            'tree_id' => $tree->id(),
        ] + $params);
    }

    private function configured(Tree $tree): bool
    {
        return $this->treePreference($tree, 'CONFIGURED', '0') === '1';
    }

    /** @var array<string,array<string,string>> Per-request cache of module-owned long-text settings. */
    private array $treeSettingsCache = [];

    private function treePreference(Tree $tree, string $key, string $default): string
    {
        $token = $tree->getPreference('POTTS_HERO_STORAGE_KEY', '');
        if ($key === 'CONFIGURED' || $token === '') {
            // Read beta.4's native preferences until the next successful save.
            return $tree->getPreference('POTTS_HERO_' . $key, $default);
        }

        try {
            return $this->storedTreeSettings($token)[$key] ?? $default;
        } catch (RuntimeException|\JsonException) {
            // A corrupt or missing settings payload must never expose old images.
            return $default;
        }
    }

    /** @return array<string,string> */
    private function storedTreeSettings(string $token): array
    {
        if (preg_match('/^[a-f0-9]{24}$/D', $token) !== 1) {
            throw new RuntimeException('Invalid slideshow storage key');
        }
        if (!array_key_exists($token, $this->treeSettingsCache)) {
            $settings = json_decode($this->getPreference('TREE_' . $token, ''), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($settings)) {
                throw new RuntimeException('Invalid slideshow settings');
            }
            foreach ($settings as $key => $value) {
                if (!array_key_exists($key, self::DEFAULTS) || !is_string($value)) {
                    throw new RuntimeException('Invalid slideshow setting');
                }
            }
            $this->treeSettingsCache[$token] = $settings;
        }

        return $this->treeSettingsCache[$token];
    }

    private function setTreePreference(Tree $tree, string $key, string $value): void
    {
        if ($key === 'CONFIGURED') {
            $tree->setPreference('POTTS_HERO_CONFIGURED', $value);
            return;
        }

        // webtrees 2.2 gedcom_setting.setting_value is VARCHAR(255), so a slideshow
        // JSON list (or a long caption/URL) must use module_setting's LONGTEXT.
        // A random native tree-owned key prevents a deleted/recreated tree from
        // inheriting stale module data merely because its numeric ID was reused.
        $token = $tree->getPreference('POTTS_HERO_STORAGE_KEY', '');
        $new_storage = $token === '';
        if ($new_storage) {
            $settings = [];
            foreach (self::DEFAULTS as $setting => $default) {
                $previous = $tree->getPreference('POTTS_HERO_' . $setting, "\0");
                if ($previous !== "\0") {
                    $settings[$setting] = $previous;
                }
            }
            do {
                $token = bin2hex(random_bytes(12));
            } while ($this->getPreference('TREE_' . $token, '') !== '');
        } else {
            $settings = $this->storedTreeSettings($token);
        }

        $settings[$key] = $value;
        $this->setPreference('TREE_' . $token, json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($new_storage) {
            $tree->setPreference('POTTS_HERO_STORAGE_KEY', $token);
        }
        $this->treeSettingsCache[$token] = $settings;
    }

    /** @return array<string,string> */
    private function defaultsForTree(Tree $tree): array
    {
        return array_replace(self::DEFAULTS, [
            'KICKER' => I18N::translate('Family history'),
            'TITLE' => I18N::translate('Welcome to %s', $tree->title()),
            'SUBTITLE' => '',
            'BUTTON_1_TEXT' => I18N::translate('Explore the tree'),
            'BUTTON_1_URL' => '',
            'BUTTON_2_TEXT' => '',
            'BUTTON_2_URL' => '',
            'SHOW_BUTTON_1' => '0',
            'SHOW_BUTTON_2' => '0',
        ]);
    }

    private function assertAdministrator(ServerRequestInterface $request): void
    {
        $user = Validator::attributes($request)->user();

        if (!Auth::isAdmin($user)) {
            throw new HttpAccessDeniedException();
        }
    }

    /** @return array<string,string> */
    private function settings(Tree $tree): array
    {
        $settings = [];
        $configured = $this->configured($tree);

        foreach ($this->defaultsForTree($tree) as $key => $default) {
            if ($key === 'SLIDES_JSON') {
                continue;
            }

            $settings[$key] = $configured ? $this->treePreference($tree, $key, $default) : $default;
        }

        foreach (['ENABLED', 'SHOW_BUTTON_1', 'SHOW_BUTTON_2', 'DOTS', 'RANDOM_START'] as $key) {
            $settings[$key] = $settings[$key] === '1' ? '1' : '0';
        }

        $interval = (int) $settings['INTERVAL'];
        $settings['INTERVAL'] = (string) max(3500, $interval);

        $transition_speed = (int) ($settings['TRANSITION_SPEED'] ?? self::DEFAULTS['TRANSITION_SPEED']);
        $settings['TRANSITION_SPEED'] = (string) min(5000, max(300, $transition_speed));

        $caption_offset = (int) ($settings['CAPTION_OFFSET'] ?? self::DEFAULTS['CAPTION_OFFSET']);
        $settings['CAPTION_OFFSET'] = (string) min(120, max(0, $caption_offset));

        if (!array_key_exists($settings['LAYOUT'], $this->layoutChoices())) {
            $settings['LAYOUT'] = self::DEFAULTS['LAYOUT'];
        }

        if (!array_key_exists($settings['IMAGE_FIT'], $this->fitChoices())) {
            $settings['IMAGE_FIT'] = self::DEFAULTS['IMAGE_FIT'];
        }

        if (!array_key_exists($settings['FRAME_STYLE'], $this->frameChoices())) {
            $settings['FRAME_STYLE'] = self::DEFAULTS['FRAME_STYLE'];
        }

        if (!array_key_exists($settings['COLOUR_MODE'], $this->colourChoices())) {
            $settings['COLOUR_MODE'] = self::DEFAULTS['COLOUR_MODE'];
        }

        if (!array_key_exists($settings['PALETTE'], $this->paletteChoices())) {
            $settings['PALETTE'] = self::DEFAULTS['PALETTE'];
        }

        if (!array_key_exists($settings['TRANSITION'], $this->transitionChoices())) {
            $settings['TRANSITION'] = self::DEFAULTS['TRANSITION'];
        }

        if (!array_key_exists($settings['CAPTION_STYLE'], $this->captionChoices())) {
            $settings['CAPTION_STYLE'] = self::DEFAULTS['CAPTION_STYLE'];
        }

        return $settings;
    }

    /** @param array<string,mixed> $data */
    private function saveSettings(Tree $tree, array $data): void
    {
        foreach (['ENABLED', 'SHOW_BUTTON_1', 'SHOW_BUTTON_2', 'DOTS', 'RANDOM_START'] as $key) {
            $field = strtolower($key);
            $this->setTreePreference($tree, $key, isset($data[$field]) && (string) $data[$field] === '1' ? '1' : '0');
        }

        foreach (['KICKER', 'TITLE', 'SUBTITLE', 'BUTTON_1_TEXT', 'BUTTON_1_URL', 'BUTTON_2_TEXT', 'BUTTON_2_URL'] as $key) {
            $field = strtolower($key);
            $value = isset($data[$field]) && is_string($data[$field]) ? trim($data[$field]) : $this->defaultsForTree($tree)[$key];
            $this->setTreePreference($tree, $key, $value);
        }

        $interval = isset($data['interval']) ? (int) $data['interval'] : (int) self::DEFAULTS['INTERVAL'];
        $this->setTreePreference($tree, 'INTERVAL', (string) max(3500, $interval));

        $transition_speed = isset($data['transition_speed']) ? (int) $data['transition_speed'] : (int) self::DEFAULTS['TRANSITION_SPEED'];
        $this->setTreePreference($tree, 'TRANSITION_SPEED', (string) min(5000, max(300, $transition_speed)));

        $caption_offset = isset($data['caption_offset']) ? (int) $data['caption_offset'] : (int) self::DEFAULTS['CAPTION_OFFSET'];
        $this->setTreePreference($tree, 'CAPTION_OFFSET', (string) min(120, max(0, $caption_offset)));

        $layout = isset($data['layout']) && is_string($data['layout']) ? $data['layout'] : self::DEFAULTS['LAYOUT'];
        $this->setTreePreference($tree, 'LAYOUT', array_key_exists($layout, $this->layoutChoices()) ? $layout : self::DEFAULTS['LAYOUT']);

        $fit = isset($data['image_fit']) && is_string($data['image_fit']) ? $data['image_fit'] : self::DEFAULTS['IMAGE_FIT'];
        $this->setTreePreference($tree, 'IMAGE_FIT', array_key_exists($fit, $this->fitChoices()) ? $fit : self::DEFAULTS['IMAGE_FIT']);

        $frame = isset($data['frame_style']) && is_string($data['frame_style']) ? $data['frame_style'] : self::DEFAULTS['FRAME_STYLE'];
        $this->setTreePreference($tree, 'FRAME_STYLE', array_key_exists($frame, $this->frameChoices()) ? $frame : self::DEFAULTS['FRAME_STYLE']);

        $colour = isset($data['colour_mode']) && is_string($data['colour_mode']) ? $data['colour_mode'] : self::DEFAULTS['COLOUR_MODE'];
        $this->setTreePreference($tree, 'COLOUR_MODE', array_key_exists($colour, $this->colourChoices()) ? $colour : self::DEFAULTS['COLOUR_MODE']);

        $palette = isset($data['palette']) && is_string($data['palette']) ? $data['palette'] : self::DEFAULTS['PALETTE'];
        $this->setTreePreference($tree, 'PALETTE', array_key_exists($palette, $this->paletteChoices()) ? $palette : self::DEFAULTS['PALETTE']);

        $transition = isset($data['transition']) && is_string($data['transition']) ? $data['transition'] : self::DEFAULTS['TRANSITION'];
        $this->setTreePreference($tree, 'TRANSITION', array_key_exists($transition, $this->transitionChoices()) ? $transition : self::DEFAULTS['TRANSITION']);

        $caption_style = isset($data['caption_style']) && is_string($data['caption_style']) ? $data['caption_style'] : self::DEFAULTS['CAPTION_STYLE'];
        $this->setTreePreference($tree, 'CAPTION_STYLE', array_key_exists($caption_style, $this->captionChoices()) ? $caption_style : self::DEFAULTS['CAPTION_STYLE']);
    }

    /**
     * Media references are resolved for every viewer. Do not return captions,
     * identifiers, paths or slide counts for inaccessible photos.
     *
     * @return array<int,array<string,string>>
     */
    private function slides(Tree $tree, bool $admin_list = false, ?UserInterface $user = null): array
    {
        if (!$this->configured($tree)) {
            return [];
        }

        $result = [];
        foreach ($this->registeredSlides($tree) as $slide) {
            if (($slide['source'] ?? '') === 'media') {
                $media = $this->accessibleMedia($tree, $slide['xref'], $user);
                $file = $media !== null ? ($this->eligibleMediaFiles($media, $user)[$slide['fact_id']] ?? null) : null;
                if (!$file instanceof MediaFile) {
                    if ($admin_list) {
                        // Keep an unavailable reference manageable, but never preview
                        // a different file or reveal it in the public block.
                        $slide['image_url'] = '';
                        $slide['source_label'] = I18N::translate('Unavailable media reference');
                        $result[] = $slide;
                    }
                    continue;
                }
                if ($admin_list) {
                    $slide['source_label'] = I18N::translate('Existing media: %s', $media->xref()) . ' — ' . basename($file->filename());
                }
            } elseif (!$this->isImage($this->imageDirectory($tree) . $slide['file'], $slide['file'])) {
                continue;
            }

            $slide['image_url'] = $this->imageUrl($tree, $slide['file']);
            $result[] = $slide;
        }

        return $result;
    }

    private function isMediaSlideId(string $id): bool
    {
        return preg_match('/^media-[a-f0-9]{32}$/D', $id) === 1;
    }

    private function accessibleMedia(Tree $tree, string $xref, ?UserInterface $user): ?Media
    {
        if (preg_match('/^' . Gedcom::REGEX_XREF . '$/D', $xref) !== 1) {
            return null;
        }

        $media = Registry::mediaFactory()->make($xref, $tree);
        $level = Auth::accessLevel($tree, $user);
        if (!$media instanceof Media || $media->tree()->id() !== $tree->id() || $media->xref() !== $xref ||
            $media->isPendingAddition() || $media->isPendingDeletion() || !$media->canShow($level)) {
            return null;
        }

        return $media;
    }

    /** @return array<string,MediaFile> The FILE fact, not just the media-record ID, identifies the chosen image. */
    private function eligibleMediaFiles(Media $media, ?UserInterface $user): array
    {
        $files = [];
        $level = Auth::accessLevel($media->tree(), $user);
        foreach ($media->facts(['FILE'], false, $level, true) as $fact) {
            if ($fact->isPendingAddition() || $fact->isPendingDeletion()) {
                continue;
            }
            $file = new MediaFile($fact->gedcom(), $media);
            if ($file->isExternal() || !$file->isImage() || !in_array($file->mimeType(), self::IMAGE_MIME_TYPES, true) || !$file->fileExists()) {
                continue;
            }
            $files[$file->factId()] = $file;
        }
        return $files;
    }

    private function addMediaSlide(Tree $tree, MediaFile $file): bool
    {
        // Call only after re-resolving the exact media FILE within this tree.
        if ($file->media()->tree()->id() !== $tree->id()) {
            return false;
        }
        $slides = $this->registeredSlides($tree);
        foreach ($slides as $slide) {
            if (($slide['source'] ?? '') === 'media' && $slide['xref'] === $file->media()->xref() && $slide['fact_id'] === $file->factId()) {
                return false;
            }
        }
        $next_sort = max([0, ...array_map(static fn (array $slide): int => (int) $slide['sort'], $slides)]) + 1;
        $slides[] = [
            'file' => 'media-' . bin2hex(random_bytes(16)),
            'source' => 'media',
            'xref' => $file->media()->xref(),
            'fact_id' => $file->factId(),
            'caption' => '',
            'alt' => '',
            'enabled' => '1',
            'sort' => (string) $next_sort,
            'focal' => 'center',
        ];
        $this->setTreePreference($tree, 'SLIDES_JSON', json_encode($slides, JSON_THROW_ON_ERROR));
        $this->setTreePreference($tree, 'CONFIGURED', '1');

        return true;
    }

    private function resolveMediaSlide(Tree $tree, string $id, UserInterface $user, bool $admin): MediaFile
    {
        if (!$this->configured($tree) || (!$admin && $this->treePreference($tree, 'ENABLED', '1') !== '1')) {
            throw new HttpNotFoundException();
        }
        foreach ($this->registeredSlides($tree) as $slide) {
            if ($slide['file'] !== $id || ($slide['source'] ?? '') !== 'media' || (!$admin && $slide['enabled'] !== '1')) {
                continue;
            }
            $media = $this->accessibleMedia($tree, $slide['xref'], $user);
            $file = $media !== null ? ($this->eligibleMediaFiles($media, $user)[$slide['fact_id']] ?? null) : null;
            if ($file instanceof MediaFile) {
                return $file;
            }
            break;
        }
        throw new HttpNotFoundException();
    }

    /** @return array<int,array<string,string>> */
    private function decodeSlides(string $json): array
    {
        $saved = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $known = [];

        foreach (is_array($saved) ? $saved : [] as $slide) {
            if (!is_array($slide) || !isset($slide['file']) || !is_string($slide['file'])) {
                continue;
            }

            $file = $slide['file'];
            $reference = [];
            if (($slide['source'] ?? '') === 'media') {
                if (!$this->isMediaSlideId($file) || !is_string($slide['xref'] ?? null) ||
                    preg_match('/^' . Gedcom::REGEX_XREF . '$/D', $slide['xref']) !== 1 ||
                    !is_string($slide['fact_id'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $slide['fact_id']) !== 1) {
                    continue;
                }
                $reference = ['source' => 'media', 'xref' => $slide['xref'], 'fact_id' => $slide['fact_id']];
            } elseif (isset($slide['source']) || !$this->isAllowedImageFilename($file)) {
                continue;
            }
            $known[$file] = $reference + [
                'file'    => $file,
                'caption' => isset($slide['caption']) && is_string($slide['caption']) ? $slide['caption'] : '',
                'alt'     => isset($slide['alt']) && is_string($slide['alt']) ? $slide['alt'] : '',
                'enabled' => isset($slide['enabled']) && (string) $slide['enabled'] === '1' ? '1' : '0',
                'sort'    => (string) (int) ($slide['sort'] ?? 0),
                'focal'   => isset($slide['focal']) && is_string($slide['focal']) && array_key_exists($slide['focal'], $this->focalChoices()) ? $slide['focal'] : 'center',
            ];
        }

        $slides = array_values($known);
        usort($slides, static fn (array $a, array $b): int => (int) $a['sort'] <=> (int) $b['sort'] ?: strcmp($a['file'], $b['file']));
        return $slides;
    }

    /** @return array<int,array<string,string>> */
    private function registeredSlides(Tree $tree): array
    {
        if (!$this->configured($tree)) {
            return [];
        }
        try {
            return $this->decodeSlides($this->treePreference($tree, 'SLIDES_JSON', '[]'));
        } catch (\JsonException) {
            // Corrupt metadata must not expose unregistered files.
            return [];
        }
    }

    private function resolveImagePath(Tree $tree, string $file, bool $admin): string
    {
        if (!$this->configured($tree) || !$this->isAllowedImageFilename($file) ||
            (!$admin && $this->treePreference($tree, 'ENABLED', '1') !== '1')) {
            throw new HttpNotFoundException();
        }

        foreach ($this->registeredSlides($tree) as $slide) {
            if ($slide['file'] === $file && ($admin || $slide['enabled'] === '1')) {
                $path = $this->imageDirectory($tree) . $file;
                if ($this->isImage($path, $file)) {
                    return $path;
                }
            }
        }

        throw new HttpNotFoundException();
    }

    /** @param array<string,mixed> $data */
    private function saveSlides(Tree $tree, array $data): void
    {
        $slides_input = isset($data['slides']) && is_array($data['slides']) ? $data['slides'] : [];
        $slides = [];

        foreach ($this->registeredSlides($tree) as $slide) {
            $file = $slide['file'];
            $input = isset($slides_input[$file]) && is_array($slides_input[$file]) ? $slides_input[$file] : [];

            $caption = isset($input['caption']) && is_string($input['caption']) ? trim($input['caption']) : $slide['caption'];
            $alt     = isset($input['alt']) && is_string($input['alt']) ? trim($input['alt']) : $slide['alt'];
            $sort    = isset($input['sort']) ? (string) (int) $input['sort'] : $slide['sort'];
            $enabled = $input === [] ? $slide['enabled'] : (isset($input['enabled']) && (string) $input['enabled'] === '1' ? '1' : '0');
            $focal   = isset($input['focal']) && is_string($input['focal']) && array_key_exists($input['focal'], $this->focalChoices()) ? $input['focal'] : $slide['focal'];

            $slides[] = array_replace($slide, [
                'caption' => $caption,
                'alt'     => $alt,
                'enabled' => $enabled,
                'sort'    => $sort,
                'focal'   => $focal,
            ]);
        }

        $this->setTreePreference($tree, 'SLIDES_JSON', (string) json_encode($slides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    }

    private function handleUploads(Tree $tree, ServerRequestInterface $request): bool
    {
        $uploaded_files = $request->getUploadedFiles();
        $files = $uploaded_files['hero_images'] ?? [];

        if ($files instanceof UploadedFileInterface) {
            $files = [$files];
        }

        if (!is_array($files)) {
            return false;
        }

        $uploaded = false;
        $slides = $this->registeredSlides($tree);
        $next_sort = max([0, ...array_map(static fn (array $slide): int => (int) $slide['sort'], $slides)]) + 1;

        foreach ($files as $file) {
            if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
                continue;
            }

            $client_filename = $file->getClientFilename() ?? 'hero-image';
            $extension = strtolower((string) pathinfo($client_filename, PATHINFO_EXTENSION));

            if (!array_key_exists($extension, self::IMAGE_MIME_TYPES)) {
                continue;
            }

            $base = strtolower((string) pathinfo($client_filename, PATHINFO_FILENAME));
            $base = (string) preg_replace('/[^a-z0-9]+/', '-', $base);
            $base = trim($base, '-') ?: 'hero-image';
            $filename = $base . '-' . bin2hex(random_bytes(4)) . '.' . $extension;
            $destination = $this->imageDirectory($tree) . $filename;

            $this->ensureImageDirectory($tree);
            $file->moveTo($destination);

            if (!$this->isImage($destination, $filename)) {
                @unlink($destination);
                continue;
            }

            $slides[] = [
                'file'    => $filename,
                'caption' => '',
                'alt'     => '',
                'enabled' => '1',
                'sort'    => (string) $next_sort,
                'focal'   => 'center',
            ];
            $next_sort++;
            $uploaded = true;
        }

        if ($uploaded) {
            $this->setTreePreference($tree, 'SLIDES_JSON', (string) json_encode($slides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
        }

        return $uploaded;
    }

    private function deleteSlide(Tree $tree, string $file): void
    {
        if (!$this->configured($tree) || (!$this->isAllowedImageFilename($file) && !$this->isMediaSlideId($file))) {
            throw new HttpNotFoundException();
        }

        $slides = $this->decodeSlides($this->treePreference($tree, 'SLIDES_JSON', '[]'));
        $found = array_values(array_filter($slides, static fn (array $slide): bool => $slide['file'] === $file));

        if ($found === []) {
            throw new HttpNotFoundException();
        }

        $slides = array_values(array_filter($slides, static fn (array $slide): bool => $slide['file'] !== $file));
        // Revoke access before removing the file. Unregistered files are never served.
        $this->setTreePreference($tree, 'SLIDES_JSON', json_encode($slides, JSON_THROW_ON_ERROR));
        // Removing an existing media slide never deletes or modifies the underlying GEDCOM media or file.
        if (($found[0]['source'] ?? '') === 'media') {
            return;
        }
        $path = $this->imageDirectory($tree) . $file;
        if (is_file($path) && !is_link($path)) {
            unlink($path);
        }
    }

    private function isAllowedImageFilename(string $file): bool
    {
        $extension = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));

        return $file === basename($file) && !str_contains($file, '\\') && !str_contains($file, "\0") && array_key_exists($extension, self::IMAGE_MIME_TYPES);
    }

    private function isImage(string $path, string $file): bool
    {
        if (!$this->isAllowedImageFilename($file) || !is_file($path) || is_link($path) || is_link(dirname($path)) || is_link(rtrim($this->legacyDirectory(), '/')) || !is_readable($path)) {
            return false;
        }

        return mime_content_type($path) === self::IMAGE_MIME_TYPES[strtolower((string) pathinfo($file, PATHINFO_EXTENSION))];
    }

    private function legacyDirectory(): string
    {
        return Webtrees::DATA_DIR . 'potts-hero-slideshow/';
    }

    private function imageDirectory(Tree $tree): string
    {
        return $this->legacyDirectory() . 'tree-v2-' . $tree->id() . '/';
    }

    private function protectDirectory(string $directory): void
    {
        if (is_link(rtrim($directory, '/')) || (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory))) {
            throw new RuntimeException('Unable to create slideshow directory');
        }
        $htaccess = $directory . '.htaccess';
        if (is_link($htaccess) || (!is_file($htaccess) && file_put_contents($htaccess, "Require all denied\nDeny from all\n") === false)) {
            throw new RuntimeException('Unable to protect slideshow directory');
        }
    }

    private function ensureImageDirectory(Tree $tree): void
    {
        $this->protectDirectory($this->legacyDirectory());
        $this->protectDirectory($this->imageDirectory($tree));
    }

    private function hasLegacySettings(): bool
    {
        foreach (self::DEFAULTS as $key => $value) {
            if ($this->getPreference($key, "\0") !== "\0") {
                return true;
            }
        }
        $root = $this->legacyDirectory();
        if (is_dir($root) && !is_link(rtrim($root, '/'))) {
            foreach (scandir($root) ?: [] as $file) {
                if ($this->isAllowedImageFilename($file) && is_file($root . $file)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Explicit administrator-only copy; never called during page or image rendering. */
    private function migrateLegacy(Tree $tree): void
    {
        $this->ensureImageDirectory($tree);
        $lock_path = $this->legacyDirectory() . '.migration.lock';
        if (is_link($lock_path)) {
            throw new RuntimeException('Invalid migration lock');
        }
        $lock = fopen($lock_path, 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to lock legacy slideshow');
        }

        try {
            if (!flock($lock, LOCK_EX) || !$this->hasLegacySettings() || $this->configured($tree) || $this->getPreference('LEGACY_ADOPTED_TREE_ID') !== '') {
                throw new RuntimeException('Legacy slideshow already assigned or tree configured');
            }

            $settings = [];
            foreach (self::DEFAULTS as $key => $default) {
                $settings[$key] = $this->getPreference($key, $default);
            }

            $slides = $this->decodeSlides($settings['SLIDES_JSON']);
            $known = array_column($slides, 'file');
            // Legacy versions automatically displayed loose images in the global folder.
            foreach (scandir($this->legacyDirectory()) ?: [] as $file) {
                if ($this->isAllowedImageFilename($file) && is_file($this->legacyDirectory() . $file) && !in_array($file, $known, true)) {
                    $slides[] = ['file' => $file, 'caption' => '', 'alt' => '', 'enabled' => '1', 'sort' => (string) (count($slides) + 1), 'focal' => 'center'];
                }
            }

            foreach ($slides as &$slide) {
                $file = $slide['file'];
                $source = $this->legacyDirectory() . $file;
                if (!$this->isImage($source, $file)) {
                    throw new RuntimeException('Missing or invalid legacy slideshow image');
                }

                $destination = $this->imageDirectory($tree) . $file;
                // Never overwrite any file, including a previous partial copy.
                if (file_exists($destination) || is_link($destination)) {
                    $file = bin2hex(random_bytes(12)) . '.' . strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
                    $destination = $this->imageDirectory($tree) . $file;
                }
                $source_hash = hash_file('sha256', $source);
                if ($source_hash === false || !copy($source, $destination) || !$this->isImage($destination, $file) || $source_hash !== hash_file('sha256', $destination)) {
                    throw new RuntimeException('Legacy slideshow copy did not verify');
                }
                $slide['file'] = $file;
            }
            unset($slide);

            $settings['SLIDES_JSON'] = json_encode($slides, JSON_THROW_ON_ERROR);
            DB::connection()->transaction(function () use ($settings, $tree): void {
                foreach ($settings as $key => $value) {
                    $this->setTreePreference($tree, $key, $value);
                }
                $this->setTreePreference($tree, 'CONFIGURED', '1');
                $this->setPreference('LEGACY_ADOPTED_TREE_ID', (string) $tree->id());
            });
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function imageUrl(Tree $tree, string $file): string
    {
        return route('module', [
            'module' => $this->name(),
            'action' => 'Image',
            'tree_id' => $tree->id(),
            'file'   => $file,
        ]);
    }

    /** @return array<string,string> */
    private function layoutChoices(): array
    {
        return [
            'classic'   => I18N::translate('Classic framed hero'),
            'editorial' => I18N::translate('Editorial split'),
        ];
    }

    /** @return array<string,string> */
    private function fitChoices(): array
    {
        return [
            'contain' => I18N::translate('Show whole image'),
            'cover'   => I18N::translate('Fill frame and crop edges'),
        ];
    }

    /** @return array<string,string> */
    private function frameChoices(): array
    {
        return [
            'vintage' => I18N::translate('Vintage exact frame'),
            'mount'   => I18N::translate('Offset photo mount'),
            'simple'  => I18N::translate('Simple frame'),
            'none'    => I18N::translate('No frame'),
        ];
    }

    /** @return array<string,string> */
    private function colourChoices(): array
    {
        return [
            'soft'   => I18N::translate('Soft historic'),
            'colour' => I18N::translate('Original colour'),
            'sepia'  => I18N::translate('Sepia'),
            'mono'   => I18N::translate('Black and white'),
        ];
    }

    /** @return array<string,string> */
    private function paletteChoices(): array
    {
        return [
            'auto'          => I18N::translate('Automatic from theme'),
            'heritage'      => I18N::translate('Heritage blue and gold'),
            'neutral-light' => I18N::translate('Neutral light'),
            'neutral-dark'  => I18N::translate('Neutral dark'),
        ];
    }

    /** @return array<string,string> */
    private function transitionChoices(): array
    {
        return [
            'fade'       => I18N::translate('Gentle fade'),
            'zoom'       => I18N::translate('Fade with slow zoom'),
            'slide-left' => I18N::translate('Slide from right'),
            'slide-up'   => I18N::translate('Slide from below'),
            'blur'       => I18N::translate('Soft focus fade'),
            'random'     => I18N::translate('Random effect'),
        ];
    }

    /** @return array<string,string> */
    private function captionChoices(): array
    {
        return [
            'below'   => I18N::translate('Caption strip below frame'),
            'overlay' => I18N::translate('Overlay title on image'),
            'hidden'  => I18N::translate('Hide image titles'),
        ];
    }


    /** @return array<string,string> */
    private function startChoices(): array
    {
        return [
            '0' => I18N::translate('First slide in saved order'),
            '1' => I18N::translate('Randomise image order each visit'),
        ];
    }

    /** @return array<string,string> */
    private function focalChoices(): array
    {
        return [
            'center' => I18N::translate('Centre'),
            'top'    => I18N::translate('Top'),
            'bottom' => I18N::translate('Bottom'),
            'left'   => I18N::translate('Left'),
            'right'  => I18N::translate('Right'),
        ];
    }
}
