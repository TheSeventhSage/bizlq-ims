<?php
/**
 * BIZLQ UI components (shared; load explicitly: require vendor/bizlq/core/views/components.php). Small PHP helpers that return HTML built from the semantic design
 * tokens (resources/tailwind.css + tailwind.config.js). The same component names and
 * signatures exist in the IMS so the two products read as one family.
 *
 * Colour is ALWAYS a semantic utility (bg-primary, text-ink-2, bg-success-bg ...), never a
 * raw palette class, so re-theming stays a token edit.
 */

if (!function_exists('ui_icon')) {
    /** ui_icon('plus', 'w-4 h-4') returns an outline <svg>. Unknown names fall back to "dots". */
    function ui_icon(string $name, string $cls = 'w-4 h-4', float $sw = 1.8): string
    {
        static $paths = [
            'plus'         => 'M12 5v14M5 12h14',
            'search'       => 'M21 21l-4.3-4.3M17 11a6 6 0 11-12 0 6 6 0 0112 0z',
            'download'     => 'M12 4v12m0 0l-4-4m4 4l4-4M4 20h16',
            'upload'       => 'M12 20V8m0 0l-4 4m4-4l4 4M4 4h16',
            'filter'       => 'M3 5h18M6 12h12M10 19h4',
            'chevron'      => 'M6 9l6 6 6-6',
            'chevron-r'    => 'M9 5l7 7-7 7',
            'x'            => 'M6 18L18 6M6 6l12 12',
            'check'        => 'M5 13l4 4L19 7',
            'check-circle' => 'M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z',
            'alert'        => 'M12 9v4m0 4h.01M10.3 3.9L2 18a2 2 0 001.7 3h16.6a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z',
            'info'         => 'M12 16v-5m0-3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
            'inbox'        => 'M20 13v6a1 1 0 01-1 1H5a1 1 0 01-1-1v-6m16 0l-2.5-7A1 1 0 0016.6 5H7.4a1 1 0 00-.9.6L4 13m16 0h-5l-1 2h-4l-1-2H4',
            'dots'         => 'M5 12h.01M12 12h.01M19 12h.01',
            'pencil'       => 'M15.5 5.5l3 3M4 20l4-1 10.5-10.5a2.1 2.1 0 00-3-3L5 16l-1 4z',
            'trash'        => 'M4 7h16M9 7V5a1 1 0 011-1h4a1 1 0 011 1v2m-8 0v12a1 1 0 001 1h8a1 1 0 001-1V7',
            'external'     => 'M14 5h5v5m0-5l-8 8M9 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-3',
            'box'          => 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10',
            'home'         => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
            'users'        => 'M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 10-4-4 4 4 0 004 4zm6 0a3 3 0 10-2.5-4.5',
            'tag'          => 'M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-5 5a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 10V5a2 2 0 012-2z',
            'cog'          => 'M10.3 4.3a1.7 1.7 0 013.4 0 1.7 1.7 0 002.5 1l.1-.1a1.7 1.7 0 012.4 2.4l-.1.1a1.7 1.7 0 001 2.5 1.7 1.7 0 010 3.4 1.7 1.7 0 00-1 2.5l.1.1a1.7 1.7 0 01-2.4 2.4l-.1-.1a1.7 1.7 0 00-2.5 1 1.7 1.7 0 01-3.4 0 1.7 1.7 0 00-2.5-1l-.1.1a1.7 1.7 0 01-2.4-2.4l.1-.1a1.7 1.7 0 00-1-2.5 1.7 1.7 0 010-3.4 1.7 1.7 0 001-2.5l-.1-.1a1.7 1.7 0 012.4-2.4l.1.1a1.7 1.7 0 002.5-1zM15 12a3 3 0 11-6 0 3 3 0 016 0z',
            'logout'       => 'M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1',
            'phone'        => 'M3 5a2 2 0 012-2h2.3a1 1 0 01.95.68l1.1 3.3a1 1 0 01-.5 1.2l-1.6.8a11 11 0 005.4 5.4l.8-1.6a1 1 0 011.2-.5l3.3 1.1a1 1 0 01.68.95V19a2 2 0 01-2 2A16 16 0 013 5z',
            'chat'         => 'M8 10h8M8 14h5m-9 6l1.5-4.2A8 8 0 1112 20a8 8 0 01-3.5-.8L4 20z',
            'note'         => 'M8 7h8M8 11h8M8 15h4M6 3h12a1 1 0 011 1v16a1 1 0 01-1 1H6a1 1 0 01-1-1V4a1 1 0 011-1z',
            'clock'        => 'M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z',
            'receipt'      => 'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2',
            'grid'         => 'M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z',
            'lock'         => 'M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z',
        ];
        $d = $paths[$name] ?? $paths['dots'];
        return '<svg class="' . e($cls) . '" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="' . $sw . '" aria-hidden="true">'
             . '<path stroke-linecap="round" stroke-linejoin="round" d="' . $d . '"/></svg>';
    }
}

/* ---- Button / link. variant: primary|secondary|ghost|subtle|danger|whatsapp|link.
   opts: href, variant, size(sm|md), icon, iconRight, type, attrs(raw string), class, aria. */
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
            'whatsapp'  => 'bg-success-fg text-white hover:brightness-110 shadow-sm',
            'link'      => 'text-primary-strong hover:underline',
        ];
        $sizes = ['md' => 'px-4 py-2.5 text-sm', 'sm' => 'px-3 py-2 text-[13px]'];
        $cls = 'inline-flex items-center justify-center gap-2 rounded-lg font-semibold transition-colors whitespace-nowrap '
             . ($variants[$variant] ?? $variants['primary']) . ' ' . ($sizes[$size] ?? $sizes['md'])
             . (isset($o['class']) ? ' ' . $o['class'] : '');
        $inner = (!empty($o['icon']) ? ui_icon($o['icon'], 'w-4 h-4', 2) : '')
               . '<span>' . e($label) . '</span>'
               . (!empty($o['iconRight']) ? ui_icon($o['iconRight'], 'w-4 h-4', 2.2) : '');
        $attrs = $o['attrs'] ?? '';
        if (!empty($o['href'])) {
            return '<a href="' . e($o['href']) . '" class="' . $cls . '" ' . $attrs . '>' . $inner . '</a>';
        }
        $type = $o['type'] ?? 'button';
        return '<button type="' . e($type) . '" class="' . $cls . '" ' . $attrs . '>' . $inner . '</button>';
    }
}

/* ---- The standard, discoverable "Export CSV" action (same look as the IMS). */
if (!function_exists('ui_export')) {
    function ui_export(string $href, string $label = 'Export CSV'): string
    {
        return ui_btn($label, ['href' => $href, 'variant' => 'ghost', 'size' => 'sm', 'icon' => 'download']);
    }
}

/* ---- Status badge. tone: success|warning|danger|info|primary|neutral. */
if (!function_exists('ui_badge')) {
    function ui_badge(string $label, string $tone = 'neutral', bool $dot = true): string
    {
        $tones = [
            'success' => ['bg-success-bg text-success-fg', 'bg-success'],
            'warning' => ['bg-warning-bg text-warning-fg', 'bg-warning'],
            'danger'  => ['bg-danger-bg text-danger-fg',   'bg-danger'],
            'info'    => ['bg-info-bg text-info-fg',       'bg-info'],
            'primary' => ['bg-primary-soft text-primary-strong', 'bg-primary'],
            'neutral' => ['bg-surface-2 text-ink-2',       'bg-ink-3'],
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
        $act = !empty($o['actions']) ? '<div class="sm:ml-auto flex flex-wrap items-center gap-2">' . $o['actions'] . '</div>' : '';
        return '<div class="flex flex-wrap items-end gap-3 mb-5">'
             . '<div class="min-w-0"><h1 class="text-2xl font-extrabold tracking-tight text-ink break-words">' . e($title) . '</h1>' . $sub . '</div>'
             . $act . '</div>';
    }
}

/* ---- Card / panel. ui_panel_open(['title','subtitle','actions','class','pad']) ... ui_panel_close(). */
if (!function_exists('ui_panel_open')) {
    function ui_panel_open(array $o = []): string
    {
        $cls = 'bg-surface border border-line rounded-2xl shadow-sm' . (isset($o['class']) ? ' ' . $o['class'] : '');
        $html = '<section class="' . $cls . '">';
        if (!empty($o['title']) || !empty($o['actions'])) {
            $sub   = !empty($o['subtitle']) ? '<p class="text-xs text-ink-2 mt-0.5">' . e($o['subtitle']) . '</p>' : '';
            $title = !empty($o['title']) ? '<div class="min-w-0"><h2 class="text-sm font-bold text-ink">' . e($o['title']) . '</h2>' . $sub . '</div>' : '<div></div>';
            $act   = !empty($o['actions']) ? '<div class="flex items-center gap-2 shrink-0">' . $o['actions'] . '</div>' : '';
            $html .= '<div class="flex items-center justify-between gap-3 px-4 sm:px-5 py-3.5 border-b border-line">' . $title . $act . '</div>';
        }
        $pad = ($o['pad'] ?? true) ? '<div class="p-4 sm:p-5">' : '<div>';
        return $html . $pad;
    }
    function ui_panel_close(): string { return '</div></section>'; }
}

/* ---- Stat / KPI tile. opts: label, value (string), sub. Values render in the mono face. */
if (!function_exists('ui_stat')) {
    function ui_stat(array $o): string
    {
        $sub = !empty($o['sub']) ? '<p class="mt-1 text-xs text-ink-3">' . e($o['sub']) . '</p>' : '';
        return '<div class="bg-surface border border-line rounded-2xl p-4 shadow-sm">'
             . '<p class="text-xs font-semibold text-ink-2">' . e($o['label']) . '</p>'
             . '<p class="mt-2 text-xl sm:text-2xl font-extrabold tracking-tight text-ink font-mono tnum break-words">' . e((string)$o['value']) . '</p>' . $sub . '</div>';
    }
}

/* ---- Filter chip: toggleable pill; pass active + raw attrs (an href for a link chip). */
if (!function_exists('ui_filter_chip')) {
    function ui_filter_chip(string $label, bool $active = false, string $attrs = ''): string
    {
        $cls = $active
            ? 'bg-primary-soft border-primary-border text-primary-strong'
            : 'bg-surface border-line text-ink-2 hover:bg-surface-2';
        $tag = str_contains($attrs, 'href') ? 'a' : 'button';
        return "<{$tag} class=\"inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-[13px] font-semibold border transition-colors {$cls}\" {$attrs}>" . e($label) . "</{$tag}>";
    }
}

/* ---- Empty state. opts: icon, title, body, action(raw HTML), tone(primary|neutral). */
if (!function_exists('ui_empty')) {
    function ui_empty(array $o): string
    {
        $tone = ($o['tone'] ?? 'neutral') === 'primary' ? 'bg-primary-soft text-primary-strong' : 'bg-surface-2 text-ink-3';
        $body = !empty($o['body']) ? '<p class="mt-1 text-sm text-ink-3 max-w-sm mx-auto">' . e($o['body']) . '</p>' : '';
        $act  = !empty($o['action']) ? '<div class="mt-5">' . $o['action'] . '</div>' : '';
        return '<div class="text-center py-12 px-4">'
             . '<div class="w-14 h-14 mx-auto rounded-2xl flex items-center justify-center ' . $tone . '">' . ui_icon($o['icon'] ?? 'inbox', 'w-7 h-7', 1.6) . '</div>'
             . '<p class="mt-4 text-sm font-semibold text-ink">' . e($o['title'] ?? '') . '</p>' . $body . $act . '</div>';
    }
}

/* ---- Table shell. Rows are page-specific. */
if (!function_exists('ui_table_open')) {
    function ui_table_open(array $headers, string $minW = 'min-w-[640px]'): string
    {
        $th = '';
        foreach ($headers as $h) {
            $align = (($h['align'] ?? '') === 'right') ? ' text-right' : ' text-left';
            $th .= '<th scope="col" class="px-4 py-3 text-[11px] font-bold uppercase tracking-wider text-ink-3 bg-surface-2 border-b border-line whitespace-nowrap' . $align . '">' . e($h['label'] ?? '') . '</th>';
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

/* Shared input class string so every form control looks the same. */
if (!function_exists('ui_input_class')) {
    function ui_input_class(): string
    {
        return 'w-full px-3 py-2.5 bg-surface border border-line-2 rounded-lg text-sm text-ink placeholder:text-ink-3 focus:border-primary';
    }
}

/* ---- Pagination. $pg from paginate(); links keep the current query string. */
if (!function_exists('ui_pagination')) {
    function ui_pagination(array $pg): string
    {
        if ($pg['totalPages'] <= 1) return '';
        $link = fn(int $p) => '?' . url_with(['page' => $p > 1 ? $p : null]);
        $html = '<nav class="flex flex-wrap items-center gap-2 mt-4 text-sm" aria-label="Pages">';
        $html .= '<span class="text-ink-3">Page ' . $pg['page'] . ' of ' . $pg['totalPages'] . ' (' . number_format($pg['total']) . ' customers)</span>';
        $html .= '<div class="flex gap-1 ml-auto">';
        if ($pg['page'] > 1) {
            $html .= '<a href="' . e($link($pg['page'] - 1)) . '" class="px-3 py-2 rounded-lg border border-line text-ink-2 hover:bg-surface-2">Back</a>';
        }
        if ($pg['page'] < $pg['totalPages']) {
            $html .= '<a href="' . e($link($pg['page'] + 1)) . '" class="px-3 py-2 rounded-lg border border-line text-ink-2 hover:bg-surface-2">Next</a>';
        }
        return $html . '</div></nav>';
    }
}

if (!function_exists('ui_bizz')) {
    // A flash message the bizz toast shows on page load.
    function ui_bizz(?array $flash): string
    {
        if (!$flash || ($flash['msg'] ?? '') === '') return '';
        $type = in_array($flash['type'] ?? '', ['success', 'error', 'warning', 'info'], true) ? $flash['type'] : 'info';
        return '<div data-bizz="' . $type . '" hidden>' . e((string)$flash['msg']) . '</div>';
    }
}
