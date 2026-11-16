<?php
/**
 * BIZLQ UI components. Small PHP helpers that return HTML built from the semantic
 * design tokens (see resources/tailwind.css + tailwind.config.js). Pages compose
 * these inside their ob_start() buffer so every screen shares one system: change a
 * component here and the whole app updates.
 *
 * Colour is ALWAYS a semantic utility (bg-primary, text-ink-2, bg-success-bg ...),
 * never a raw Tailwind palette class, so re-theming stays a token edit.
 *
 * Required from view_helper.php, so any page that renders a view has these available.
 */

/* ---- Icons: a small registry of outline (Heroicons-style) glyphs used by components.
   ui_icon('plus', 'w-4 h-4') returns an <svg>. Names are also reused by pages. */
if (!function_exists('ui_icon')) {
    function ui_icon(string $name, string $cls = 'w-4 h-4', float $sw = 1.8): string
    {
        static $paths = [
            'plus'        => 'M12 5v14M5 12h14',
            'search'      => 'M21 21l-4.3-4.3M17 11a6 6 0 11-12 0 6 6 0 0112 0z',
            'download'    => 'M12 4v12m0 0l-4-4m4 4l4-4M4 20h16',
            'upload'      => 'M12 20V8m0 0l-4 4m4-4l4 4M4 4h16',
            'filter'      => 'M3 5h18M6 12h12M10 19h4',
            'chevron'     => 'M6 9l6 6 6-6',
            'chevron-r'   => 'M9 5l7 7-7 7',
            'x'           => 'M6 18L18 6M6 6l12 12',
            'check'       => 'M5 13l4 4L19 7',
            'check-circle'=> 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z',
            'alert'       => 'M12 9v4m0 4h.01M10.3 3.9L2 18a2 2 0 001.7 3h16.6a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z',
            'info'        => 'M12 16v-5m0-3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
            'inbox'       => 'M20 13v6a1 1 0 01-1 1H5a1 1 0 01-1-1v-6m16 0l-2.5-7A1 1 0 0016.6 5H7.4a1 1 0 00-.9.6L4 13m16 0h-5l-1 2h-4l-1-2H4',
            'dots'        => 'M5 12h.01M12 12h.01M19 12h.01',
            'pencil'      => 'M15.5 5.5l3 3M4 20l4-1 10.5-10.5a2.1 2.1 0 00-3-3L5 16l-1 4z',
            'trash'       => 'M4 7h16M9 7V5a1 1 0 011-1h4a1 1 0 011 1v2m-8 0v12a1 1 0 001 1h8a1 1 0 001-1V7',
            'external'    => 'M14 5h5v5m0-5l-8 8M9 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-3',
            'box'         => 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10',
            'history'     => 'M12 8v4l3 3m6-3a9 9 0 11-9-9 9 9 0 016.36 2.64M21 3v6h-6',
            'truck'       => 'M3 7h11v8H3V7zm11 3h4l3 3v2h-7v-5zM7 19a2 2 0 100-4 2 2 0 000 4zm10 0a2 2 0 100-4 2 2 0 000 4z',
            'scan'        => 'M4 8V5a1 1 0 011-1h3M4 16v3a1 1 0 001 1h3m9-16h3a1 1 0 011 1v3m-4 12h3a1 1 0 001-1v-3M5 12h14',
            'users'       => 'M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 10-4-4 4 4 0 004 4zm6 0a3 3 0 10-2.5-4.5',
        ];
        $d = $paths[$name] ?? $paths['dots'];
        return '<svg class="' . e($cls) . '" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="' . $sw . '">'
             . '<path stroke-linecap="round" stroke-linejoin="round" d="' . $d . '"/></svg>';
    }
}

/* ---- Button / link. variant: primary|secondary|ghost|subtle|danger|link.
   opts: href, variant, size(sm|md), icon, iconRight, type, attrs(raw string), class. */
if (!function_exists('ui_btn')) {
    function ui_btn(string $label, array $o = []): string
    {
        $variant = $o['variant'] ?? 'primary';
        $size    = $o['size'] ?? 'md';
        $variants = [
            'primary'   => 'bg-primary text-primary-fg hover:bg-primary-strong shadow-sm',
            'secondary' => 'bg-secondary text-secondary-fg hover:bg-secondary-strong shadow-sm',
            'ghost'     => 'bg-surface text-ink border border-line hover:bg-surface-2 shadow-sm',
            'subtle'    => 'bg-surface-2 text-ink-2 hover:bg-surface-3',
            'danger'    => 'bg-danger text-white hover:brightness-95 shadow-sm',
            'link'      => 'text-primary-strong hover:underline',
        ];
        $sizes = ['md' => 'px-4 py-2 text-sm', 'sm' => 'px-3 py-1.5 text-[13px]'];
        $cls = 'inline-flex items-center gap-2 rounded-lg font-semibold transition-colors whitespace-nowrap '
             . ($variants[$variant] ?? $variants['primary']) . ' ' . ($sizes[$size] ?? $sizes['md'])
             . (isset($o['class']) ? ' ' . $o['class'] : '');
        $ic  = $size === 'sm' ? 'w-4 h-4' : 'w-4 h-4';
        $inner = (!empty($o['icon']) ? ui_icon($o['icon'], $ic, 2) : '')
               . '<span>' . e($label) . '</span>'
               . (!empty($o['iconRight']) ? ui_icon($o['iconRight'], $ic, 2.2) : '');
        $attrs = $o['attrs'] ?? '';
        if (!empty($o['href'])) {
            return '<a href="' . e($o['href']) . '" class="' . $cls . '" ' . $attrs . '>' . $inner . '</a>';
        }
        $type = $o['type'] ?? 'button';
        return '<button type="' . e($type) . '" class="' . $cls . '" ' . $attrs . '>' . $inner . '</button>';
    }
}

/* ---- Convenience: the standard, discoverable "Export CSV" affordance (backlog B3). */
if (!function_exists('ui_export')) {
    function ui_export(string $href, string $label = 'Export CSV'): string
    {
        return ui_btn($label, ['href' => $href, 'variant' => 'ghost', 'size' => 'sm', 'icon' => 'download']);
    }
}

/* ---- Status badge. tone: success|warning|danger|info|primary|neutral. $dot adds a dot. */
if (!function_exists('ui_badge')) {
    function ui_badge(string $label, string $tone = 'neutral', bool $dot = true): string
    {
        $tones = [
            'success' => ['bg-success-bg text-success-fg', 'bg-success'],
            'warning' => ['bg-warning-bg text-warning-fg', 'bg-warning'],
            'danger'  => ['bg-danger-bg text-danger-fg',   'bg-danger'],
            'info'    => ['bg-info-bg text-info-fg',        'bg-info'],
            'primary' => ['bg-primary-soft text-primary-strong', 'bg-primary'],
            'neutral' => ['bg-surface-2 text-ink-2',        'bg-ink-3'],
        ];
        [$wrap, $dotc] = $tones[$tone] ?? $tones['neutral'];
        $d = $dot ? '<span class="w-1.5 h-1.5 rounded-full ' . $dotc . '"></span>' : '';
        return '<span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold ' . $wrap . '">' . $d . e($label) . '</span>';
    }
}

/* ---- Page header: title, optional subtitle, right-aligned actions (raw HTML). */
if (!function_exists('ui_page_header')) {
    function ui_page_header(string $title, array $o = []): string
    {
        $sub = !empty($o['subtitle']) ? '<p class="mt-1 text-sm text-ink-2">' . e($o['subtitle']) . '</p>' : '';
        $act = !empty($o['actions']) ? '<div class="ml-auto flex items-center gap-2">' . $o['actions'] . '</div>' : '';
        $size = $o['size'] ?? 'lg';
        $h = $size === 'lg' ? 'text-2xl' : 'text-xl';
        return '<div class="flex flex-wrap items-end gap-4 mb-6">'
             . '<div><h1 class="' . $h . ' font-extrabold tracking-tight text-ink">' . e($title) . '</h1>' . $sub . '</div>'
             . $act . '</div>';
    }
}

/* ---- Card / panel. ui_panel_open(['title'=>, 'subtitle'=>, 'actions'=>, 'class'=>, 'pad'=>bool]) ... ui_panel_close(). */
if (!function_exists('ui_panel_open')) {
    function ui_panel_open(array $o = []): string
    {
        $cls = 'bg-surface border border-line rounded-2xl shadow-sm' . (isset($o['class']) ? ' ' . $o['class'] : '');
        $html = '<div class="' . $cls . '">';
        if (!empty($o['title']) || !empty($o['actions'])) {
            $eyebrow = !empty($o['eyebrow']) ? '<p class="text-[11px] font-bold uppercase tracking-widest text-ink-3 mt-0.5">' . e($o['eyebrow']) . '</p>' : '';
            $sub     = !empty($o['subtitle']) ? '<p class="text-xs text-ink-2 mt-0.5">' . e($o['subtitle']) . '</p>' : '';
            $title   = !empty($o['title']) ? '<div><h2 class="text-sm font-bold text-ink">' . e($o['title']) . '</h2>' . $eyebrow . $sub . '</div>' : '<div></div>';
            $act     = !empty($o['actions']) ? '<div class="flex items-center gap-2">' . $o['actions'] . '</div>' : '';
            $html   .= '<div class="flex items-center justify-between gap-3 px-5 py-4 border-b border-line">' . $title . $act . '</div>';
        }
        $pad = ($o['pad'] ?? true) ? '<div class="p-5">' : '<div>';
        return $html . $pad;
    }
    function ui_panel_close(): string { return '</div></div>'; }
}

/* ---- Stat / KPI tile. opts: label, value, prefix, delta, deltaDir(up|down), sub. */
if (!function_exists('ui_stat')) {
    function ui_stat(array $o): string
    {
        $delta = '';
        if (!empty($o['delta'])) {
            $up = ($o['deltaDir'] ?? 'up') === 'up';
            $cls = $up ? 'text-success-fg bg-success-bg' : 'text-danger-fg bg-danger-bg';
            $ar  = $up ? '&#9650;' : '&#9660;';
            $delta = '<span class="text-[11px] font-bold px-1.5 py-0.5 rounded-md ' . $cls . '">' . $ar . ' ' . e($o['delta']) . '</span>';
        }
        // $prefix is always a trusted, config-defined symbol (CURRENCY_SYMBOL, e.g. "&#8358;"),
        // never user input - render raw like the $ar arrows above, or e() double-escapes the
        // entity into literal "&#8358;" text (matches how money() also renders it unescaped).
        $prefix = !empty($o['prefix']) ? '<span class="text-sm font-semibold text-ink-3 mr-0.5">' . $o['prefix'] . '</span>' : '';
        $sub    = !empty($o['sub']) ? '<p class="mt-1 text-xs text-ink-3">' . e($o['sub']) . '</p>' : '';
        return '<div class="min-w-0 bg-surface border border-line rounded-2xl p-4 shadow-sm" title="' . e(strip_tags(html_entity_decode((string)($o['prefix'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) . $o['value']) . '">'
             . '<div class="flex items-start justify-between gap-2"><p class="text-xs font-semibold text-ink-2">' . e($o['label']) . '</p>' . $delta . '</div>'
             . '<p class="mt-2 text-xl sm:text-2xl font-extrabold leading-tight tracking-tight text-ink tnum [overflow-wrap:anywhere]">' . $prefix . e($o['value']) . '</p>' . $sub . '</div>';
    }
}

/* ---- Filter chip (backlog B2). Toggleable pill; pass active + raw attrs (e.g. an href or @click). */
if (!function_exists('ui_filter_chip')) {
    function ui_filter_chip(string $label, bool $active = false, string $attrs = '', bool $caret = false): string
    {
        $cls = $active
            ? 'bg-primary-soft border-primary-border text-primary-strong'
            : 'bg-surface border-line text-ink-2 hover:bg-surface-2';
        $tag = str_contains($attrs, 'href') ? 'a' : 'button';
        $c   = $caret ? ui_icon('chevron', 'w-3.5 h-3.5', 2.4) : '';
        return "<{$tag} class=\"inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-[13px] font-semibold border transition-colors {$cls}\" {$attrs}>" . e($label) . $c . "</{$tag}>";
    }
}

/* ---- Empty state. opts: icon, title, body, action(raw HTML), tone(primary|neutral). */
if (!function_exists('ui_empty')) {
    function ui_empty(array $o): string
    {
        $tone = ($o['tone'] ?? 'neutral') === 'primary' ? 'bg-primary-soft text-primary-strong' : 'bg-surface-2 text-ink-3';
        $body = !empty($o['body']) ? '<p class="mt-1 text-sm text-ink-3 max-w-sm mx-auto">' . e($o['body']) . '</p>' : '';
        $act  = !empty($o['action']) ? '<div class="mt-5">' . $o['action'] . '</div>' : '';
        return '<div class="text-center py-16">'
             . '<div class="w-14 h-14 mx-auto rounded-2xl flex items-center justify-center ' . $tone . '">' . ui_icon($o['icon'] ?? 'inbox', 'w-7 h-7', 1.6) . '</div>'
             . '<p class="mt-4 text-sm font-semibold text-ink">' . e($o['title'] ?? '') . '</p>' . $body . $act . '</div>';
    }
}

/* ---- Table shell. ui_table_open([['label'=>'Product'], ['label'=>'Qty','align'=>'right'], ...]) ... ui_table_close().
   Rows are page-specific: use <tr class="hover:bg-surface-2 border-b border-line last:border-0"> with
   <td class="px-4 py-3 text-sm text-ink"> (add "text-right" to align numbers). */
if (!function_exists('ui_table_open')) {
    function ui_table_open(array $headers, string $minW = 'min-w-[640px]'): string
    {
        $th = '';
        foreach ($headers as $h) {
            $align = (($h['align'] ?? '') === 'right') ? ' text-right' : ' text-left';
            $th .= '<th class="px-4 py-3 text-[11px] font-bold uppercase tracking-wider text-ink-3 bg-surface-2 border-b border-line whitespace-nowrap' . $align . '">' . e($h['label'] ?? '') . '</th>';
        }
        return '<div class="bg-surface border border-line rounded-2xl shadow-sm overflow-hidden">'
             . '<div class="overflow-x-auto"><table class="w-full border-collapse ' . $minW . '"><thead><tr>' . $th . '</tr></thead><tbody>';
    }
    function ui_table_close(): string { return '</tbody></table></div></div>'; }
}

/* ---- Form field wrapper. opts: label, hint, for, required. $control is the raw input HTML. */
if (!function_exists('ui_field')) {
    function ui_field(string $control, array $o = []): string
    {
        $req   = !empty($o['required']) ? ' <span class="text-danger">*</span>' : '';
        $for   = !empty($o['for']) ? ' for="' . e($o['for']) . '"' : '';
        $label = !empty($o['label']) ? '<label' . $for . ' class="block text-xs font-bold uppercase tracking-wide text-ink-3 mb-1.5">' . e($o['label']) . $req . '</label>' : '';
        $hint  = !empty($o['hint']) ? '<p class="mt-1.5 text-xs text-ink-3">' . e($o['hint']) . '</p>' : '';
        return '<div>' . $label . $control . $hint . '</div>';
    }
}

if (!function_exists('ui_trend')) {
    function ui_trend(?float $pct, bool $upIsBad = false): string
    {
        if ($pct === null) return '';
        $up   = $pct >= 0;
        $good = $upIsBad ? !$up : $up;
        $cls  = $good ? 'bg-success-bg text-success-fg' : 'bg-danger-bg text-danger-fg';
        $path = $up ? 'M7 17L17 7M9 7h8v8' : 'M7 7l10 10M17 9v8H9';
        return '<span class="inline-flex items-center gap-1 h-7 px-2 rounded-md text-sm font-semibold ' . $cls . '" title="Compared with the 30 days before">'
             . '<svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="' . $path . '"/></svg>'
             . number_format(abs($pct), 1) . '%</span>';
    }
}

if (!function_exists('ui_spark')) {
    function ui_spark(array $points): string
    {
        $n = count($points);
        if ($n < 2) return '';
        $max = max(1, max($points));
        $xy  = [];
        foreach (array_values($points) as $i => $v) {
            $xy[] = round($i / ($n - 1) * 100, 2) . ',' . round(30 - max(0, $v) / $max * 26, 2);
        }
        $line = implode(' ', $xy);
        return '<svg class="w-full h-full" viewBox="0 0 100 32" preserveAspectRatio="none" aria-hidden="true">'
             . '<polygon points="0,32 ' . $line . ' 100,32" fill="currentColor" opacity=".1"/>'
             . '<polyline points="' . $line . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/></svg>';
    }
}
