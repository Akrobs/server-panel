<?php
declare(strict_types=1);

/**
 * Собственный набор двухтонных иконок панели (сетка 48×48).
 * Каждая иконка: [заливка-подложка, контур]. Контур рисуется градиентом оттенка, подложка — тем же оттенком с прозрачностью.
 */
const ICONS = [
    'home' => ['<path d="M7 22L24 8l17 14v15a4 4 0 0 1-4 4H11a4 4 0 0 1-4-4z"/>', '<path d="M7 22L24 8l17 14v15a4 4 0 0 1-4 4H11a4 4 0 0 1-4-4z"/><path d="M19 41V29h10v12"/>'],
    'gauge' => ['<circle cx="24" cy="26" r="16"/>', '<path d="M12.7 37.300a16 16 0 1 1 22.600 0"/><path d="M24 26l7-8"/><path d="M24 26h.1"/>'],
    'sites' => ['<rect x="6" y="8" width="36" height="32" rx="7"/>', '<rect x="6" y="8" width="36" height="32" rx="7"/><path d="M6 17h36"/><path d="M12 12.500h.1M17 12.500h.1"/><rect x="12" y="23" width="11" height="11" rx="3"/><path d="M29 25h7M29 32h5"/>'],
    'newsite' => ['<rect x="6" y="8" width="36" height="32" rx="7"/>', '<rect x="6" y="8" width="36" height="32" rx="7"/><path d="M6 17h36"/><path d="M12 12.500h.1M17 12.500h.1"/><path d="M24 22.500v12M18 28.500h12"/>'],
    'shield' => ['<path d="M24 6l15 5v12c0 9-7 16-15 19-8-3-15-10-15-19V11z"/>', '<path d="M24 6l15 5v12c0 9-7 16-15 19-8-3-15-10-15-19V11z"/><path d="M17 24l5 5 9-10"/>'],
    'lock' => ['<rect x="9" y="20" width="30" height="22" rx="7"/>', '<rect x="9" y="20" width="30" height="22" rx="7"/><path d="M16 20v-5a8 8 0 0 1 16 0v5"/><circle cx="24" cy="29.500" r="2.500"/><path d="M24 32v4"/>'],
    'db' => ['<path d="M10 12v24c0 2.800 6.300 5 14 5s14-2.200 14-5V12c0 2.800-6.300 5-14 5s-14-2.200-14-5z"/>', '<ellipse cx="24" cy="12" rx="14" ry="5"/><path d="M10 12v24c0 2.800 6.300 5 14 5s14-2.200 14-5V12"/><path d="M10 24c0 2.800 6.300 5 14 5s14-2.200 14-5"/>'],
    'dump' => ['<rect x="7" y="7" width="34" height="34" rx="9"/>', '<rect x="7" y="7" width="34" height="34" rx="9"/><path d="M24 14v14"/><path d="M17.500 22l6.500 6.500 6.500-6.500"/><path d="M16 34.500h16"/>'],
    'backup' => ['<rect x="6" y="9" width="36" height="9" rx="3.500"/><path d="M9 18h30v18a4 4 0 0 1-4 4H13a4 4 0 0 1-4-4z"/>', '<rect x="6" y="9" width="36" height="9" rx="3.500"/><path d="M9 18v18a4 4 0 0 0 4 4h22a4 4 0 0 0 4-4V18"/><path d="M19.500 26h9"/>'],
    'services' => ['<circle cx="31" cy="13" r="4.500"/><circle cx="17" cy="24" r="4.500"/><circle cx="28" cy="35" r="4.500"/>', '<path d="M8 13h18.500M35.500 13H40M8 24h4.500M21.500 24H40M8 35h15.500M32.500 35H40"/><circle cx="31" cy="13" r="4.500"/><circle cx="17" cy="24" r="4.500"/><circle cx="28" cy="35" r="4.500"/>'],
    'server' => ['<rect x="7" y="8" width="34" height="13" rx="5"/><rect x="7" y="27" width="34" height="13" rx="5"/>', '<rect x="7" y="8" width="34" height="13" rx="5"/><rect x="7" y="27" width="34" height="13" rx="5"/><path d="M14 14.500h.1M14 33.500h.1"/><path d="M22 14.500h12M22 33.500h12"/>'],
    'chart' => ['<path d="M14 31l7-9 6 5 10-13v21H14z"/>', '<path d="M9 8v24a3 3 0 0 0 3 3h28"/><path d="M14 31l7-9 6 5 10-13"/>'],
    'update' => ['<circle cx="24" cy="24" r="15"/>', '<path d="M39 24a15 15 0 0 1-27.500 8.300"/><path d="M9 24a15 15 0 0 1 27.500-8.300"/><path d="M37 7.500v8.500h-8.500"/><path d="M11 40.500V32h8.500"/>'],
    'cron' => ['<circle cx="24" cy="24" r="17"/>', '<circle cx="24" cy="24" r="17"/><path d="M24 13v11l7 5"/>'],
    'ftp' => ['<path d="M6 14a4 4 0 0 1 4-4h8l4 5h16a4 4 0 0 1 4 4v15a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4z"/>', '<path d="M6 14a4 4 0 0 1 4-4h8l4 5h16a4 4 0 0 1 4 4v15a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4z"/><path d="M24 33.500V22.500"/><path d="M19 27.500l5-5 5 5"/>'],
    'mail' => ['<rect x="6" y="10" width="36" height="28" rx="7"/>', '<rect x="6" y="10" width="36" height="28" rx="7"/><path d="M8.500 15l15.500 12 15.500-12"/>'],
    'dns' => ['<circle cx="24" cy="24" r="17"/>', '<circle cx="24" cy="24" r="17"/><ellipse cx="24" cy="24" rx="7.500" ry="17"/><path d="M7 24h34"/>'],
    'tools' => ['<circle cx="24" cy="24" r="17"/>', '<path d="M30.500 9.500a9 9 0 0 0-11 11.500L8 32.500a4 4 0 0 0 0 5.500l2 2a4 4 0 0 0 5.500 0L27 28.500a9 9 0 0 0 11.500-11l-6 6-5-1.500-1.500-5z"/>'],
    'radar' => ['<circle cx="24" cy="24" r="17"/>', '<circle cx="24" cy="24" r="17"/><circle cx="24" cy="24" r="9"/><path d="M24 24l11-9"/><path d="M24 24h.1"/>'],
    'bolt' => ['<path d="M27 5L10 27h12l-2 16 18-23H26z"/>', '<path d="M27 5L10 27h12l-2 16 18-23H26z"/>'],
    'globe' => ['<circle cx="24" cy="24" r="17"/>', '<circle cx="24" cy="24" r="17"/><path d="M7 24h34"/><path d="M24 7c5 5 7 11 7 17s-2 12-7 17c-5-5-7-11-7-17s2-12 7-17z"/>'],
    'route' => ['<circle cx="11" cy="36" r="5"/><circle cx="37" cy="12" r="5"/>', '<circle cx="11" cy="36" r="5"/><circle cx="37" cy="12" r="5"/><path d="M16 36h13a7 7 0 0 0 0-14H19a7 7 0 0 1 0-14h13"/>'],
    'pulse' => ['<rect x="6" y="9" width="36" height="30" rx="8"/>', '<rect x="6" y="9" width="36" height="30" rx="8"/><path d="M11 25h6l4-9 6 17 4-8h6"/>'],
    'layers' => ['<path d="M24 7l18 9-18 9-18-9z"/>', '<path d="M24 7l18 9-18 9-18-9z"/><path d="M6 24l18 9 18-9"/><path d="M6 32l18 9 18-9"/>'],
    'key' => ['<circle cx="16" cy="30" r="9"/>', '<circle cx="16" cy="30" r="9"/><path d="M22.500 23.500L40 6"/><path d="M33 13l5 5M28 18l4 4"/>'],
    'moon' => ['<path d="M38 28.500A15 15 0 0 1 19.500 10 15 15 0 1 0 38 28.500z"/>', '<path d="M38 28.500A15 15 0 0 1 19.500 10 15 15 0 1 0 38 28.500z"/>'],
    'sun' => ['<circle cx="24" cy="24" r="8"/>', '<circle cx="24" cy="24" r="8"/><path d="M24 6v4M24 38v4M6 24h4M38 24h4M11.300 11.300l2.800 2.800M33.900 33.900l2.800 2.800M36.700 11.300l-2.800 2.800M14.100 33.900l-2.800 2.800"/>'],
    'exit' => ['', '<path d="M20 8h-7a5 5 0 0 0-5 5v22a5 5 0 0 0 5 5h7"/><path d="M19 24h21M32 16l8 8-8 8"/>'],
    'bell' => ['<path d="M12 34h24l-3-5.500V21a9 9 0 0 0-18 0v7.500z"/>', '<path d="M12 34h24l-3-5.500V21a9 9 0 0 0-18 0v7.500z"/><path d="M20 38.500a4 4 0 0 0 8 0"/><path d="M24 8v4"/>'],
    'cpu' => ['<rect x="11" y="11" width="26" height="26" rx="6"/>', '<rect x="11" y="11" width="26" height="26" rx="6"/><rect x="19" y="19" width="10" height="10" rx="2.500"/><path d="M18 6v5M30 6v5M18 37v5M30 37v5M6 18h5M6 30h5M37 18h5M37 30h5"/>'],
    'stats' => ['<rect x="8" y="24" width="8" height="16" rx="3"/><rect x="20" y="9" width="8" height="31" rx="3"/><rect x="32" y="17" width="8" height="23" rx="3"/>', '<rect x="8" y="24" width="8" height="16" rx="3"/><rect x="20" y="9" width="8" height="31" rx="3"/><rect x="32" y="17" width="8" height="23" rx="3"/>'],
    'settings' => ['<circle cx="24" cy="24" r="12"/>', '<circle cx="24" cy="24" r="12"/><circle cx="24" cy="24" r="4.500"/><path d="M24 6v6M24 36v6M6 24h6M36 24h6M11.300 11.300l4.200 4.200M32.500 32.500l4.200 4.200M36.700 11.300l-4.200 4.200M15.500 32.500l-4.200 4.200"/>'],
    'search' => ['<circle cx="21" cy="21" r="12"/>', '<circle cx="21" cy="21" r="12"/><path d="M30 30l10 10"/>'],
    'ai' => ['<rect x="9" y="15" width="30" height="23" rx="8"/>', '<rect x="9" y="15" width="30" height="23" rx="8"/><path d="M24 15v-5"/><circle cx="24" cy="7.500" r="2.500"/><path d="M18.500 24.500v3.500M29.500 24.500v3.500"/><path d="M20 33h8"/><path d="M9 25H5.500M39 25h3.500"/>'],
    'folder' => ['<path d="M6 14a4 4 0 0 1 4-4h9l4 5h15a4 4 0 0 1 4 4v15a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4z"/>', '<path d="M6 14a4 4 0 0 1 4-4h9l4 5h15a4 4 0 0 1 4 4v15a4 4 0 0 1-4 4H10a4 4 0 0 1-4-4z"/>'],
    'file' => ['<path d="M13 6h15l9 9v23a4 4 0 0 1-4 4H13a4 4 0 0 1-4-4V10a4 4 0 0 1 4-4z"/>', '<path d="M13 6h15l9 9v23a4 4 0 0 1-4 4H13a4 4 0 0 1-4-4V10a4 4 0 0 1 4-4z"/><path d="M28 6v9h9"/>'],
    'bug' => ['<ellipse cx="24" cy="28" rx="9.500" ry="12"/>', '<ellipse cx="24" cy="28" rx="9.500" ry="12"/><path d="M18 17a6 6 0 0 1 12 0"/><path d="M24 20v20"/><path d="M14.500 25H7M14.500 31H7.500M15.500 36.500l-5 4M33.500 25H41M33.500 31h7M32.500 36.500l5 4M19 11l-3-4M29 11l3-4"/>'],
    'bulb' => ['<path d="M17 31.500a13 13 0 1 1 14 0V36H17z"/>', '<path d="M17 31.500a13 13 0 1 1 14 0V36H17z"/><path d="M18.500 40h11M21 44h6"/><path d="M24 36v-9l-3.500-4M24 27l3.500-4"/>'],
    'help' => ['<circle cx="24" cy="24" r="17"/>', '<circle cx="24" cy="24" r="17"/><path d="M19 19.500a5 5 0 1 1 7.300 4.400c-1.600.900-2.300 1.900-2.300 3.600"/><path d="M24 33.500h.1"/>'],
];

const ICON_HUES = [
    'teal' => ['#2dd4bf', '#0b7a70'], 'blue' => ['#60a5fa', '#2a55d6'], 'violet' => ['#a78bfa', '#6238d8'],
    'orange' => ['#fdba74', '#e2620f'], 'rose' => ['#fda4b8', '#d92c62'], 'green' => ['#6ee7a0', '#16894a'],
    'amber' => ['#fcd34d', '#c97a05'], 'sky' => ['#67d5f5', '#0b7fb0'],
];

/** Градиенты для контуров, выводятся один раз на странице. */
function icon_defs(): string
{
    $h = '<svg width="0" height="0" style="position:absolute" aria-hidden="true"><defs>';
    foreach (ICON_HUES as $k => $c) {
        $h .= '<linearGradient id="ig-' . $k . '" gradientUnits="userSpaceOnUse" x1="4" y1="4" x2="44" y2="44"><stop offset="0" stop-color="' . $c[0] . '"/><stop offset="1" stop-color="' . $c[1] . '"/></linearGradient>';
    }
    return $h . '</defs></svg>';
}

/** Логотип Dewiar: тот же знак, что и на значке вкладки. */
function brand_logo(): string
{
    return '<svg class="brand-mark" viewBox="4 4 24 24" aria-hidden="true"><rect x="4" y="4" width="24" height="24" rx="5.5" fill="#141414"/><path fill="#fff" d="M8.500 8.500H14.800V12.500H12.500V19.700H19.700V12.500H17.500V8.500H23.500V23.500H8.500Z"/></svg>';
}

function icon(string $name, string $hue = 'teal', int $size = 44): string
{
    $i = ICONS[$name] ?? ICONS['help'];
    $c = ICON_HUES[$hue] ?? ICON_HUES['teal'];
    return '<svg class="ico" width="' . $size . '" height="' . $size . '" viewBox="0 0 48 48" aria-hidden="true">'
        . '<g fill="' . $c[1] . '" fill-opacity="0.14" stroke="none">' . $i[0] . '</g>'
        . '<g fill="none" stroke="url(#ig-' . $hue . ')" stroke-width="' . ($size < 30 ? '3.2' : '2.6') . '" stroke-linecap="round" stroke-linejoin="round">' . $i[1] . '</g></svg>';
}
