<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$index = file_get_contents($root . '/public/index.php');
$css = file_get_contents($root . '/public/assets/app.css');
$js = file_get_contents($root . '/public/assets/app.js');

$assertions = 0;
$assert = static function (bool $condition, string $message) use (&$assertions): void {
    $assertions++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$assert(is_string($index) && is_string($css) && is_string($js), 'The navigation and asset files must be readable.');
$themePosition = strpos($index, '<?php render_theme_picker(); ?>');
$homePosition = strpos($index, 'title="Ir al catálogo principal"');
$settingsPosition = strpos($index, 'href="index.php?view=settings"');
$assert($themePosition !== false && $homePosition !== false && $settingsPosition !== false, 'Theme, Home and Settings controls must exist.');
$assert($themePosition < $homePosition && $homePosition < $settingsPosition, 'The Home button must be between the theme picker and Settings.');
$assert(str_contains($index, '<div class="brand" aria-label="SMNP Printer">'), 'The brand must remain a non-clickable identity element.');
$assert(!str_contains($index, '<a class="brand" href="index.php">'), 'The brand must not be the primary navigation link.');
$assert(str_contains($index, "function ui_icon(string \$name"), 'The server-rendered SVG icon helper must exist.');
$assert(substr_count($index, '<?= ui_icon(') >= 35, 'Navigation, forms and device actions must expose recognizable icons.');
$assert(str_contains($css, '.ui-icon {') && str_contains($css, '.button-icon {'), 'SVG icons must have shared responsive styles.');
$assert(str_contains($js, 'function setButtonLabel(button, label)') && str_contains($js, "button.appendChild(icon)"), 'Dynamic button labels must preserve their existing icon.');
$assert(str_contains($js, 'setButtonIcon(copyAll,') && str_contains($js, 'setButtonIcon(retryButton,'), 'Dynamically created copy controls must receive icons too.');

fwrite(STDOUT, "Navigation and SVG icon tests passed: {$assertions} assertions.\n");
