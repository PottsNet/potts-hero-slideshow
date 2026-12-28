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
