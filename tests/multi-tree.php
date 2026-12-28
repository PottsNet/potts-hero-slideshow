<?php
declare(strict_types=1);

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Container;
use Fisharebest\Webtrees\Contracts\RouteFactoryInterface;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Factories\ResponseFactory;
use Fisharebest\Webtrees\GuestUser;
use Fisharebest\Webtrees\Http\Exceptions\HttpNotFoundException;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Module\ModuleBlockInterface;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Tree;
use Illuminate\Support\Collection;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;

require getenv('RUNNER_TEMP') . '/webtrees-release/webtrees/vendor/autoload.php';
I18N::init('en-AU', true);
$module = require dirname(__DIR__) . '/module.php';
$module->setName('potts_hero_slideshow');

function check(bool $valid, string $message): void {
    if (!$valid) throw new RuntimeException($message);
}
function call(object $object, string $method, mixed ...$args): mixed {
    return (new ReflectionMethod($object, $method))->invoke($object, ...$args);
}
function denied(callable $callback, string $message): void {
    try { $callback(); } catch (HttpNotFoundException) { return; }
    throw new RuntimeException($message);
}

class FixtureTrees extends TreeService {
    public function __construct(public array $visible) {}
    public function all(): Collection { return new Collection($this->visible); }
}
class FixtureAdmin extends GuestUser {
    public function getPreference(string $setting_name, string $default = ''): string {
        return $setting_name === UserInterface::PREF_IS_ADMINISTRATOR ? '1' : $default;
    }
}

$db = new DB();
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$db->setAsGlobal();
DB::connection()->statement('CREATE TABLE module_setting (module_name TEXT, setting_name TEXT CHECK(length(setting_name) <= 32), setting_value TEXT, PRIMARY KEY(module_name, setting_name))');
DB::connection()->statement('CREATE TABLE module_privacy (gedcom_id INTEGER, interface TEXT, module_name TEXT, access_level INTEGER)');
DB::connection()->statement('CREATE TABLE gedcom_setting (gedcom_id INTEGER, setting_name TEXT CHECK(length(setting_name) <= 32), setting_value TEXT CHECK(length(setting_value) <= 255), PRIMARY KEY(gedcom_id, setting_name))');
DB::connection()->statement('CREATE TABLE user_gedcom_setting (user_id INTEGER, gedcom_id INTEGER, setting_name TEXT, setting_value TEXT)');
DB::connection()->statement('CREATE TABLE log (log_type TEXT, log_message TEXT, ip_address TEXT, user_id INTEGER, gedcom_id INTEGER)');
Registry::cache(new CacheFactory());
$factory = new Psr17Factory();
Registry::responseFactory(new ResponseFactory($factory, $factory));
Registry::routeFactory(new class implements RouteFactoryInterface {
    public function route(string $route_name, array $parameters = []): string { return '/' . $route_name . '?' . http_build_query($parameters); }
    public function routeMap(): \Aura\Router\Map { throw new RuntimeException('not needed'); }
});
$newTree = static fn (int $id, string $title): Tree => new Tree($id, 'fixture-' . $id, $title, '', 'fixture.ged', true, false, null, null);
$alpha = $newTree(7101, 'Alpha');
$beta = $newTree(7102, 'Beta');
$gamma = $newTree(7103, 'Gamma');
$service = new FixtureTrees([$alpha, $beta, $gamma]);
Registry::container((new Container())->set(TreeService::class, $service)->set(\Psr\Http\Message\ResponseFactoryInterface::class, $factory));

$root = call($module, 'legacyDirectory');
check(!is_dir($root), 'Tests require a fresh official webtrees extraction');
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aXc0AAAAASUVORK5CYII=');
mkdir($root, 0775, true);
file_put_contents($root . 'legacy.png', $png);
file_put_contents($root . 'loose.png', $png);
$module->setPreference('TITLE', 'Legacy family title');
$module->setPreference('LAYOUT', 'editorial');
$legacySlides = [
    ['file'=>'legacy.png','caption'=>'Private caption','enabled'=>'0','sort'=>'2','focal'=>'left'],
    ['file'=>'missing.png','caption'=>'Missing image','enabled'=>'1','sort'=>'1'],
];
for ($i = 1; $i <= 14; ++$i) {
    $file = 'extra-' . $i . '.png';
    file_put_contents($root . $file, $png);
    $legacySlides[] = ['file'=>$file, 'caption'=>str_repeat('Long caption ', 10), 'enabled'=>'1', 'sort'=>(string)($i + 2)];
}
$legacyJson = json_encode($legacySlides, JSON_THROW_ON_ERROR);
check(strlen($legacyJson) > 255, 'Legacy fixture must exceed the real webtrees tree-setting field capacity');
$module->setPreference('SUBTITLE', str_repeat('Long subtitle ', 30));
$module->setPreference('SLIDES_JSON', $legacyJson);

check(call($module, 'settings', $alpha)['TITLE'] === 'Welcome to Alpha', 'New tree must not receive global title');
check(call($module, 'slides', $alpha) === [], 'Visitor must not auto-migrate or discover legacy photos');
check(!is_dir(call($module, 'imageDirectory', $alpha)), 'Page read never creates a tree directory');
denied(fn()=>call($module, 'resolveImagePath', $alpha, 'legacy.png', false), 'Unconfigured tree exposed a legacy photo');

try {
    call($module, 'migrateLegacy', $alpha);
    throw new LogicException('Missing image did not prevent migration');
} catch (RuntimeException) {
    check($module->getPreference('LEGACY_ADOPTED_TREE_ID') === '', 'Unsuccessful migration marked complete');
    check(!call($module, 'configured', $alpha), 'Unsuccessful migration published settings');
}
file_put_contents($root . 'missing.png', $png);
call($module, 'migrateLegacy', $alpha);
check(call($module, 'settings', $alpha)['TITLE'] === 'Legacy family title', 'Migration preserves title');
check(call($module, 'settings', $alpha)['LAYOUT'] === 'editorial', 'Migration preserves beta.3 layout');
check(count(call($module, 'slides', $alpha)) === 17, 'Migration preserves registered and loose images with real 255-character tree column limit');
check(call($module, 'settings', $alpha)['SUBTITLE'] === str_repeat('Long subtitle ', 30), 'Migration preserves long text');
$token = $alpha->getPreference('POTTS_HERO_STORAGE_KEY', '');
check(preg_match('/^[a-f0-9]{24}$/D', $token) === 1, 'Native tree owns a short random storage key');
check(strlen($module->getPreference('TREE_' . $token)) > 255, 'Long settings stored in module_setting');
check($module->getPreference('LEGACY_ADOPTED_TREE_ID') === (string)$alpha->id(), 'Migration marks exact tree');
check(call($module, 'settings', $newTree(7101, 'Alpha'))['TITLE'] === 'Legacy family title', 'Native tree settings persist across new Tree objects');
check(DB::table('gedcom_setting')->where('gedcom_id', '=', 7101)->where('setting_name', '=', 'POTTS_HERO_CONFIGURED')->value('setting_value') === '1', 'Native tree migration marker persisted');
check(is_file($root . 'legacy.png'), 'Original photo retained');
check(call($module, 'slides', $beta) === [], 'Other tree must not inherit photos');
check(call($module, 'settings', $beta)['TITLE'] === 'Welcome to Beta', 'Other tree retains its own title');

// A tree configured successfully by beta.4 remains readable and is promoted on its next save.
$gamma->setPreference('POTTS_HERO_CONFIGURED', '1');
$gamma->setPreference('POTTS_HERO_TITLE', 'Existing beta.4 title');
$gamma->setPreference('POTTS_HERO_SLIDES_JSON', '[{"file":"old.png","enabled":"0"}]');
check(call($module, 'settings', $gamma)['TITLE'] === 'Existing beta.4 title', 'beta.4 settings remain readable');
call($module, 'setTreePreference', $gamma, 'TITLE', str_repeat('New title ', 40));
check(call($module, 'treePreference', $gamma, 'SLIDES_JSON', '[]') === '[{"file":"old.png","enabled":"0"}]', 'Promotion preserves native beta.4 slide list');
check(call($module, 'settings', $gamma)['TITLE'] === str_repeat('New title ', 40), 'Promoted settings accept long text');
check($gamma->getPreference('POTTS_HERO_STORAGE_KEY', '') !== $token, 'Trees use independent storage keys');
try {
    call($module, 'migrateLegacy', $beta);
    throw new LogicException('Legacy migration could be repeated for another tree');
} catch (RuntimeException) {
    check(!call($module, 'configured', $beta), 'Repeated migration changed second tree');
}

$legacy = array_values(array_filter(call($module, 'slides', $alpha), fn($slide)=>$slide['caption']==='Private caption'))[0];
check($legacy['focal'] === 'left', 'Migration retains focal position');
check(str_contains($legacy['image_url'], 'tree_id=7101'), 'Image URL includes owner tree');
denied(fn()=>call($module, 'resolveImagePath', $alpha, $legacy['file'], false), 'Disabled slide exposed to visitors');
check(is_file(call($module, 'resolveImagePath', $alpha, $legacy['file'], true)), 'Admin preview should display disabled slide');

call($module, 'setTreePreference', $beta, 'CONFIGURED', '1');
call($module, 'setTreePreference', $beta, 'TITLE', 'Beta-only title');
call($module, 'ensureImageDirectory', $beta);
$betaDir = call($module, 'imageDirectory', $beta);
file_put_contents($betaDir . 'beta.png', $png);
file_put_contents($betaDir . 'orphan.png', $png);
call($module, 'setTreePreference', $beta, 'SLIDES_JSON', json_encode([['file'=>'beta.png','enabled'=>'1','sort'=>'1']], JSON_THROW_ON_ERROR));
check(call($module, 'settings', $beta)['TITLE'] === 'Beta-only title', 'Independent tree settings');
check(call($module, 'settings', $alpha)['TITLE'] === 'Legacy family title', 'Saving Beta changed Alpha');
check(count(call($module, 'slides', $beta)) === 1, 'Orphan image leaked into slideshow');
denied(fn()=>call($module, 'resolveImagePath', $beta, 'orphan.png', true), 'Unregistered image exposed');
denied(fn()=>call($module, 'resolveImagePath', $beta, '../legacy.png', true), 'Traversal accepted');
denied(fn()=>call($module, 'resolveImagePath', $alpha, 'beta.png', true), 'Cross-tree file exposed');

$guest = new GuestUser();
$admin = new FixtureAdmin();
$request = fn(int $id, string $file, UserInterface $user) => (new ServerRequest('GET', 'https://example.test/module'))
    ->withAttribute('user', $user)->withQueryParams(['tree_id'=>(string)$id, 'file'=>$file]);
$response = $module->getImageAction($request(7102, 'beta.png', $guest));
check($response->getStatusCode() === 200 && (string)$response->getBody() === $png, 'Public registered image served');
check($response->getHeaderLine('Cache-Control') === 'private, no-store', 'Private image response must never enter shared cache');
$service->visible = [$alpha, $gamma];
denied(fn()=>$module->getImageAction($request(7102, 'beta.png', $guest)), 'Image action bypassed accessible tree list');
$service->visible = [$alpha, $beta, $gamma];
denied(fn()=>$module->getImageAction($request(0, 'beta.png', $guest)), 'Legacy image URL must fail closed');
DB::table('module_privacy')->insert(['gedcom_id'=>7102, 'interface'=>ModuleBlockInterface::class, 'module_name'=>$module->name(), 'access_level'=>Auth::PRIV_USER]);
Registry::cache(new CacheFactory());
denied(fn()=>$module->getImageAction($request(7102, 'beta.png', $guest)), 'Image action bypassed component access setting');
check($module->getImageAction($request(7102, 'beta.png', $admin))->getStatusCode() === 200, 'Administrator preview denied');

// Administrative reset must preserve registered images and stay in the selected tree.
$reset = (new ServerRequest('POST', 'https://example.test/module'))->withAttribute('user', $admin)
    ->withParsedBody(['tree_id'=>'7102', 'task'=>'reset']);
$redirect = $module->postAdminAction($reset);
check($redirect->getStatusCode() === 302 && str_contains($redirect->getHeaderLine('Location'), 'tree_id=7102'), 'Reset redirects to selected tree');
check(count(call($module, 'slides', $beta)) === 1 && call($module, 'settings', $beta)['TITLE'] === 'Welcome to Beta', 'Reset preserves images and restores tree defaults');
check(call($module, 'settings', $alpha)['TITLE'] === 'Legacy family title', 'Reset affected other tree');

call($module, 'setTreePreference', $beta, 'ENABLED', '0');
denied(fn()=>call($module, 'resolveImagePath', $beta, 'beta.png', false), 'Disabled slideshow image exposed');
call($module, 'deleteSlide', $beta, 'beta.png');
check(!is_file($betaDir . 'beta.png'), 'Selected slide not deleted');
check(is_file($root . 'legacy.png') && is_file(call($module, 'resolveImagePath', $alpha, $legacy['file'], true)), 'Delete affected other tree or legacy image');

echo "Multi-tree settings, explicit migration, failure/retry, file isolation, registration, visibility, direct image permissions and private caching passed.\n";

// Existing media references use the normal tree and viewer access levels. The
// fixtures expose controllable record/FILE privacy, pending updates and real
// local files, while using the actual core MediaFile, Auth and request classes.
class ReferenceTree extends \Fisharebest\Webtrees\Tree {
    public \League\Flysystem\FilesystemOperator $fixtureFilesystem;
    public function mediaFilesystem(): \League\Flysystem\FilesystemOperator {
        return $this->fixtureFilesystem;
    }
}
class ReferenceMember extends GuestUser {
    public function id(): int { return 92; }
}
class ReferenceMedia extends \Fisharebest\Webtrees\Media {
    public int $maximumAccess = Auth::PRIV_PRIVATE;
    public bool $pendingChange = false;
    public array $fileFacts = [];
    public array $fileAccess = [];
    public function canShow(?int $access_level = null): bool {
        return $access_level !== null && $access_level <= $this->maximumAccess;
    }
    public function isPendingAddition(): bool { return $this->pendingChange; }
    public function facts(array $filter = [], bool $sort = false, ?int $access_level = null, bool $ignore_deleted = false): Collection {
        if (!$this->canShow($access_level)) return new Collection();
        return (new Collection($this->fileFacts))->filter(fn($fact) =>
            ($filter === [] || in_array('FILE', $filter, true)) &&
            $access_level <= ($this->fileAccess[$fact->id()] ?? Auth::PRIV_PRIVATE) &&
            (!$ignore_deleted || !$fact->isPendingDeletion()));
    }
}
class ReferenceMediaFactory extends \Fisharebest\Webtrees\Factories\MediaFactory {
    public array $records = [];
    public function make(string $xref, Tree $tree, ?string $gedcom = null): ?\Fisharebest\Webtrees\Media {
        return $this->records[$tree->id()][$xref] ?? null;
    }
}
class ReferenceImageFactory extends \Fisharebest\Webtrees\Factories\ImageFactory {
    public array $requests = [];
    public function __construct() {}
    public function thumbnailNeedsWatermark(\Fisharebest\Webtrees\MediaFile $file, UserInterface $user): bool {
        return Auth::accessLevel($file->media()->tree(), $user) !== Auth::PRIV_NONE;
    }
    public function mediaFileThumbnailResponse(\Fisharebest\Webtrees\MediaFile $media_file, int $width, int $height, string $fit, bool $add_watermark): \Psr\Http\Message\ResponseInterface {
        $this->requests[] = [$media_file->factId(), $width, $height, $fit, $add_watermark];
        return Registry::responseFactory()->response($media_file->media()->tree()->mediaFilesystem()->read($media_file->filename()), 200, [
            'content-type'=>'image/png', 'cache-control'=>'public,max-age=31536000',
        ]);
    }
}
$mediaTree = new ReferenceTree(7104, 'fixture-7104', 'Media tree', '', 'fixture.ged', true, false, null, null);
$mediaFolder = $root . 'reference-test-media';
mkdir($mediaFolder);
$mediaTree->fixtureFilesystem = new \League\Flysystem\Filesystem(new \League\Flysystem\Local\LocalFilesystemAdapter($mediaFolder));
$mediaTree->mediaFilesystem()->write('first.png', $png);
$mediaTree->mediaFilesystem()->write('second.png', $png);
$mediaTree->mediaFilesystem()->write('document.pdf', '%PDF-1.7');
$service->visible = [$alpha, $beta, $gamma, $mediaTree];
$member = new ReferenceMember();
$mediaTree->setUserPreference($member, UserInterface::PREF_TREE_ROLE, UserInterface::ROLE_MEMBER);
$mediaFactory = new ReferenceMediaFactory();
Registry::mediaFactory($mediaFactory);
$imageFactory = new ReferenceImageFactory();
Registry::imageFactory($imageFactory);
$record = new ReferenceMedia('M1', '0 @M1@ OBJE', null, $mediaTree);
$fact = static fn(string $file) => new \Fisharebest\Webtrees\Fact('1 FILE ' . $file, $record, md5('1 FILE ' . $file));
$first = $fact('first.png');
$second = $fact('second.png');
$remote = $fact('https://example.invalid/remote.png');
$pending = $fact('pending.png');
$pending->setPendingAddition();
$mediaTree->mediaFilesystem()->write('pending.png', $png);
$record->fileFacts = [$first, $second, $remote, $fact('document.pdf'), $fact('missing.png'), $pending];
$mediaFactory->records[7104]['M1'] = $record;
$record->fileAccess[$second->id()] = Auth::PRIV_USER;
check(count(call($module, 'eligibleMediaFiles', $record, $guest)) === 1, 'Guest media files must exclude private, external, missing, non-image and pending files');
check(count(call($module, 'eligibleMediaFiles', $record, $member)) === 2, 'Member can see both eligible files');

$add_request = fn(string $xref, string $id, UserInterface $user, int $treeId = 7104) =>
    (new ServerRequest('POST', 'https://example.test/module'))->withAttribute('user', $user)
        ->withParsedBody(['tree_id'=>(string)$treeId, 'task'=>'add_media','hero_media_xref'=>$xref,'hero_media_fact_id'=>$id]);
try {
    $module->postAdminAction($add_request('M1', $first->id(), $guest));
    throw new RuntimeException('Guest added media');
} catch (\Fisharebest\Webtrees\Http\Exceptions\HttpAccessDeniedException) {}
$select_response = $module->postAdminAction($add_request('M1', '', $admin));
check(str_contains($select_response->getHeaderLine('Location'), 'media_xref=M1'), 'Multiple eligible images require explicit file choice');
check(!call($module, 'configured', $mediaTree), 'File choice must not register a slide prematurely');
$bad = $module->postAdminAction($add_request('M1', $remote->id(), $admin));
check(str_contains($bad->getHeaderLine('Location'), 'error='), 'External FILE cannot be selected');
$foreign = $module->postAdminAction($add_request('M1', $first->id(), $admin, 7102));
check(str_contains($foreign->getHeaderLine('Location'), 'error='), 'Unregistered media in another tree rejected');
foreach ([$first, $second] as $item) {
    $added = $module->postAdminAction($add_request('M1', $item->id(), $admin));
    check(str_contains($added->getHeaderLine('Location'), 'linked=1'), 'Eligible media file added');
}
$duplicate = $module->postAdminAction($add_request('M1', $first->id(), $admin));
check(str_contains($duplicate->getHeaderLine('Location'), 'error='), 'Duplicate file reference rejected');
$references = call($module, 'registeredSlides', $mediaTree);
check(count($references) === 2 && $references[0]['source'] === 'media' && $references[0]['fact_id'] === $first->id(), 'Correct exact FILE reference recorded');
$publicId = $references[0]['file'];
$privateId = $references[1]['file'];
check(!is_dir(call($module, 'imageDirectory', $mediaTree)), 'Existing media was not uploaded/copied into module storage');
call($module, 'saveSlides', $mediaTree, ['slides'=>[
    $publicId=>['caption'=>'Public caption','alt'=>'Public alt','sort'=>'2','enabled'=>'1'],
    $privateId=>['caption'=>'Private caption','alt'=>'Private alt','sort'=>'1','enabled'=>'1'],
]]);
$guestSlides = call($module, 'slides', $mediaTree, false, $guest);
check(count($guestSlides) === 1 && $guestSlides[0]['caption'] === 'Public caption', 'Private FILE caption and metadata never enter guest slideshow');
check(count(call($module, 'slides', $mediaTree, false, $member)) === 2, 'Member sees authorised slides');
check(call($module, 'registeredSlides', $mediaTree)[0]['file'] === $privateId, 'Referenced slides can be reordered and edited');
$response = $module->getImageAction($request(7104, $publicId, $guest));
check($response->getStatusCode() === 200 && $response->getHeaderLine('cache-control') === 'private, no-store', 'Referenced image has private, no-store response');
check($imageFactory->requests[0] === [$first->id(),1600,1000,'contain',true], 'Core thumbnail called with fixed bounds and guest watermark');
denied(fn()=>$module->getImageAction($request(7104, $privateId, $guest)), 'Private FILE image available to guest via direct action');
check($module->getImageAction($request(7104, $privateId, $member))->getStatusCode() === 200, 'Member may retrieve authorised private FILE');
check($module->getImageAction($request(7104, $privateId, $admin))->getStatusCode() === 200 && end($imageFactory->requests)[4] === false, 'Administrator uses correct watermark permission');
denied(fn()=>$module->getImageAction($request(7101, $publicId, $guest)), 'Cross-tree reference exposed by guessed URL');

$record->maximumAccess = Auth::PRIV_USER;
check(call($module, 'slides', $mediaTree, false, $guest) === [], 'Record becoming private hides all slides and text');
denied(fn()=>$module->getImageAction($request(7104, $publicId, $guest)), 'Previously visible URL bypassed changed record privacy');
$record->maximumAccess = Auth::PRIV_PRIVATE;
$record->pendingChange = true;
check(call($module, 'slides', $mediaTree, false, $guest) === [], 'Pending record changes preserved privacy');
$record->pendingChange = false;
$first->setPendingDeletion();
denied(fn()=>$module->getImageAction($request(7104, $publicId, $guest)), 'Pending deletion still accessible');
$record->fileFacts = [$second, $fact('first-renamed.png')];
$mediaTree->mediaFilesystem()->write('first-renamed.png', $png);
$adminSlides = call($module, 'slides', $mediaTree, true, $admin);
check(count($adminSlides) === 2 && count(array_filter($adminSlides, fn($slide)=>$slide['image_url']==='')) === 1, 'Changed FILE reference remains removable but not displayed');
denied(fn()=>$module->getImageAction($request(7104, $publicId, $admin)), 'Selected FILE changed, module silently substituted another image');

$record->fileFacts = [$first, $second];
$first = $fact('first.png');
$record->fileFacts[0] = $first;
$mediaTree->mediaFilesystem()->delete('first.png');
denied(fn()=>$module->getImageAction($request(7104, $publicId, $guest)), 'Missing file served');
$mediaTree->mediaFilesystem()->write('first.png', $png);
unset($mediaFactory->records[7104]['M1']);
check(call($module, 'slides', $mediaTree, false, $guest) === [], 'Deleted media record still displayed');
$mediaFactory->records[7104]['M1'] = $record;
call($module, 'setTreePreference', $mediaTree, 'ENABLED', '0');
denied(fn()=>$module->getImageAction($request(7104, $publicId, $guest)), 'Disabled slideshow leaks reference image');
call($module, 'setTreePreference', $mediaTree, 'ENABLED', '1');
DB::table('module_privacy')->insert(['gedcom_id'=>7104,'interface'=>ModuleBlockInterface::class,'module_name'=>$module->name(),'access_level'=>Auth::PRIV_USER]);
Registry::cache(new CacheFactory());
denied(fn()=>$module->getImageAction($request(7104, $publicId, $guest)), 'Reference bypassed block access level');
$service->visible = [$alpha,$beta,$gamma];
denied(fn()=>$module->getImageAction($request(7104, $publicId, $member)), 'Reference bypassed tree accessibility');
$service->visible = [$alpha,$beta,$gamma,$mediaTree];
call($module, 'deleteSlide', $mediaTree, $publicId);
check($mediaTree->mediaFilesystem()->fileExists('first.png') && count(call($module, 'registeredSlides', $mediaTree)) === 1, 'Removing reference touched original file or other reference');
check(call($module, 'decodeSlides', json_encode([['file'=>'media-'.str_repeat('a',32),'source'=>'media','xref'=>'../forbidden','fact_id'=>'bad']], JSON_THROW_ON_ERROR)) === [], 'Malformed media reference cannot be registered');
echo "Reference registration, exact FILE selection, per-viewer privacy, tree boundaries, pending/changed/deleted media, no-store, watermarks and removal checks passed.\n";

// Exercise native (not substituted) Media, Individual and FILE Fact privacy.
// The lookup factory provides only fixture objects; the core decides access.
DB::connection()->statement('CREATE TABLE default_resn (gedcom_id INTEGER, xref TEXT, tag_type TEXT, resn TEXT)');
DB::connection()->statement('CREATE TABLE link (l_file INTEGER, l_from TEXT, l_to TEXT, l_type TEXT)');
Registry::container()->set(\Fisharebest\Webtrees\Services\UserService::class, new \Fisharebest\Webtrees\Services\UserService());
Registry::elementFactory(new \Fisharebest\Webtrees\Factories\ElementFactory());
$mediaTree->setPreference('HIDE_LIVE_PEOPLE', '1');
DB::table('module_privacy')->where('gedcom_id', '=', 7104)->delete();
Registry::cache(new CacheFactory());
class NativeLinkedRecordFactory extends \Fisharebest\Webtrees\Factories\GedcomRecordFactory {
    public array $records = [];
    public function make(string $xref, Tree $tree, ?string $gedcom = null): ?\Fisharebest\Webtrees\GedcomRecord {
        return $this->records[$tree->id()][$xref] ?? null;
    }
}
$nativeRecordFactory = new NativeLinkedRecordFactory();
Registry::gedcomRecordFactory($nativeRecordFactory);
$native = new \Fisharebest\Webtrees\Media('MREAL', "0 @MREAL@ OBJE\n1 FILE first.png\n1 FILE second.png\n2 RESN PRIVACY", null, $mediaTree);
$mediaFactory->records[7104]['MREAL'] = $native;
$publicNative = md5('1 FILE first.png');
$privateNative = md5("1 FILE second.png\n2 RESN PRIVACY");
check($native->canShow(Auth::PRIV_PRIVATE), 'Native unlinked media record should be public');
check(array_keys(call($module, 'eligibleMediaFiles', $native, $guest)) === [$publicNative], 'Native FILE RESN filtered for guest');
check(count(call($module, 'eligibleMediaFiles', $native, $member)) === 2, 'Native FILE RESN member access retained');
foreach ([$publicNative, $privateNative] as $id) {
    check(str_contains($module->postAdminAction($add_request('MREAL', $id, $admin))->getHeaderLine('Location'), 'linked=1'), 'Native media FILE added successfully');
}
$nativeSlides = array_values(array_filter(call($module, 'registeredSlides', $mediaTree), fn($slide)=>$slide['xref']==='MREAL'));
$nativePublicId = array_values(array_filter($nativeSlides, fn($slide)=>$slide['fact_id']===$publicNative))[0]['file'];
$nativePrivateId = array_values(array_filter($nativeSlides, fn($slide)=>$slide['fact_id']===$privateNative))[0]['file'];
check($module->getImageAction($request(7104, $nativePublicId, $guest))->getStatusCode() === 200, 'Native public FILE served');
denied(fn()=>$module->getImageAction($request(7104, $nativePrivateId, $guest)), 'Native FILE RESN bypassed');
check($module->getImageAction($request(7104, $nativePrivateId, $member))->getStatusCode() === 200, 'Native FILE permitted for member');

// Native Media::canShowByType must independently apply privacy of linked people.
$nativeRecordFactory->records[7104]['IPRIVATE'] = new \Fisharebest\Webtrees\Individual('IPRIVATE', "0 @IPRIVATE@ INDI\n1 RESN PRIVACY", null, $mediaTree);
DB::table('link')->insert(['l_file'=>7104,'l_from'=>'IPRIVATE','l_to'=>'MREAL','l_type'=>'OBJE']);
Registry::cache(new CacheFactory());
check(!$native->canShow(Auth::PRIV_PRIVATE), 'Core links to private person must restrict media');
check(count(array_filter(call($module, 'slides', $mediaTree, false, $guest), fn($slide)=>$slide['xref']==='MREAL')) === 0, 'Native linked-private media hidden on home page');
denied(fn()=>$module->getImageAction($request(7104, $nativePublicId, $guest)), 'Native linked-person privacy bypassed');
check($module->getImageAction($request(7104, $nativePublicId, $member))->getStatusCode() === 200, 'Native linked-person member access works');

$mediaFactory->records[7104]['MREAL'] = new \Fisharebest\Webtrees\Media('MREAL', "0 @MREAL@ OBJE\n1 FILE first.png\n1 RESN CONFIDENTIAL", null, $mediaTree);
Registry::cache(new CacheFactory());
denied(fn()=>$module->getImageAction($request(7104, $nativePublicId, $member)), 'Native confidential media accessible to a member');
check($module->getImageAction($request(7104, $nativePublicId, $admin))->getStatusCode() === 200, 'Native confidential media available to administrator');
echo "Native webtrees record privacy, FILE restrictions and linked-person privacy verified.\n";
