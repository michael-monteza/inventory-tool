<?php
/**
 * Shared helpers for list pages: pagination, sortable column links, and
 * "back to these results" links from detail pages. Framework-free — plain
 * functions building query strings and small HTML snippets. Assumes h()
 * from includes/functions.php is already loaded by the including page.
 */

define('DEFAULT_PAGE_SIZE', 25);

function get_page_param(): int {
    $p = (int)($_GET['page'] ?? 1);
    return $p > 0 ? $p : 1;
}

function get_per_page_param(int $default = DEFAULT_PAGE_SIZE): int {
    $pp = (int)($_GET['per_page'] ?? $default);
    return in_array($pp, [10, 25, 50, 100], true) ? $pp : $default;
}

/** Validates the requested sort column against a whitelist; returns [column, dir]. */
function get_sort_params(array $allowedColumns, string $defaultColumn, string $defaultDir = 'asc'): array {
    $col = $_GET['sort'] ?? $defaultColumn;
    if (!in_array($col, $allowedColumns, true)) $col = $defaultColumn;
    $dir = strtolower($_GET['dir'] ?? $defaultDir);
    $dir = $dir === 'desc' ? 'desc' : 'asc';
    return [$col, $dir];
}

/** The current list state's query string, with optional overrides (null = remove that param). */
function list_query_string(array $overrides = []): string {
    $params = $_GET;
    unset($params['return']); // never nest a return param inside itself
    foreach ($overrides as $k => $v) {
        if ($v === null) unset($params[$k]); else $params[$k] = $v;
    }
    return http_build_query($params);
}

/** A clickable column header that toggles sort direction, with an arrow when active. */
function sort_link(string $label, string $column, string $currentCol, string $currentDir): string {
    $nextDir = ($currentCol === $column && $currentDir === 'asc') ? 'desc' : 'asc';
    $qs = list_query_string(['sort' => $column, 'dir' => $nextDir, 'page' => null]);
    $arrow = '';
    if ($currentCol === $column) {
        $arrow = $currentDir === 'asc' ? ' ▲' : ' ▼';
    }
    return '<a href="?' . h($qs) . '" class="sort-link">' . h($label) . $arrow . '</a>';
}

/** The current full request path + query string, embedded as a 'return' param on detail links. */
function current_list_url(): string {
    return $_SERVER['REQUEST_URI'];
}

/** Appends the current list state as a &return= param onto a detail link. */
function with_return(string $url): string {
    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . 'return=' . urlencode(current_list_url());
}

/** Renders "← Back to results" if a safe return URL was passed in, else a fallback link. */
function back_link(string $fallbackFile, string $fallbackLabel = 'Back to list'): string {
    $return = $_GET['return'] ?? '';
    $allowed = ['machines.php', 'network_devices.php', 'assets.php', 'employees.php', 'global_search.php'];
    $isSafe = false;
    foreach ($allowed as $file) {
        if (str_starts_with($return, $file)) { $isSafe = true; break; }
    }
    $target = $isSafe ? $return : $fallbackFile;
    $label = $isSafe ? '← Back to results' : $fallbackLabel;
    return '<a class="btn btn-outline btn-sm" href="' . h($target) . '">' . h($label) . '</a>';
}

/** Numbered pagination control (Prev / page numbers with ellipsis / Next). */
function render_pagination(int $totalRows, int $page, int $perPage): string {
    $totalPages = max(1, (int)ceil($totalRows / $perPage));
    if ($totalPages <= 1) return '';

    $html = '<div class="pagination">';
    if ($page > 1) {
        $html .= '<a href="?' . h(list_query_string(['page' => $page - 1])) . '">‹ Prev</a>';
    }
    $start = max(1, $page - 2);
    $end = min($totalPages, $page + 2);
    if ($start > 1) {
        $html .= '<a href="?' . h(list_query_string(['page' => 1])) . '">1</a>';
        if ($start > 2) $html .= '<span class="ellipsis">…</span>';
    }
    for ($p = $start; $p <= $end; $p++) {
        $html .= $p === $page
            ? '<span class="current">' . $p . '</span>'
            : '<a href="?' . h(list_query_string(['page' => $p])) . '">' . $p . '</a>';
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= '<span class="ellipsis">…</span>';
        $html .= '<a href="?' . h(list_query_string(['page' => $totalPages])) . '">' . $totalPages . '</a>';
    }
    if ($page < $totalPages) {
        $html .= '<a href="?' . h(list_query_string(['page' => $page + 1])) . '">Next ›</a>';
    }
    $html .= '</div>';
    return $html;
}

/** Row-count-aware summary line, e.g. "Showing 1–25 of 143". */
function pagination_summary(int $totalRows, int $page, int $perPage): string {
    if ($totalRows === 0) return 'No results';
    $start = ($page - 1) * $perPage + 1;
    $end = min($totalRows, $page * $perPage);
    return "Showing $start–$end of $totalRows";
}
