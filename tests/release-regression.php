<?php
declare(strict_types=1);
require getenv('RUNNER_TEMP') . '/webtrees-release/webtrees/vendor/autoload.php';
$module = require dirname(__DIR__) . '/module.php';
$defaults = (new ReflectionClass($module))->getConstant('DEFAULTS');
function check(bool $valid, string $message): void {
    if (!$valid) throw new RuntimeException($message);
}
function renderHero(array $settings, array $slides): string {
    ob_start();
    require dirname(__DIR__) . '/resources/views/block/hero.phtml';
    return ob_get_clean();
}
$slides = [['caption'=>'Example caption', 'alt'=>'Sample <photo>', 'focal'=>'left', 'image_url'=>'/example.jpg']];
$classic = renderHero($defaults, $slides);
check(str_contains($classic, 'ourfamily-hero-layout-classic') && str_contains($classic, 'ourfamily-hero-fit-contain') && str_contains($classic, 'ourfamily-hero-caption-strip'), 'Classic retains its frame and caption strip');
$editorial = renderHero(array_replace($defaults, ['LAYOUT'=>'editorial']), $slides);
check(str_contains($editorial, 'ourfamily-hero-layout-editorial') && str_contains($editorial, 'ourfamily-hero-fit-cover') && str_contains($editorial, 'ourfamily-hero-caption-hidden'), 'Editorial uses crop and hidden captions');
check(!str_contains($editorial, 'ourfamily-hero-caption-strip') && !str_contains($editorial, '<figcaption'), 'Editorial suppresses visible captions');
check(str_contains($editorial, 'object-position: left center') && str_contains($editorial, 'Sample &lt;photo&gt;'), 'Editorial retains focal point and escaped alt text');
$unknown = renderHero(array_replace($defaults, ['LAYOUT'=>'invalid']), $slides);
check(str_contains($unknown, 'ourfamily-hero-layout-classic'), 'Unknown layout falls back to classic');
echo "Classic, editorial, fallback, focal point and caption regression checks passed.\n";
