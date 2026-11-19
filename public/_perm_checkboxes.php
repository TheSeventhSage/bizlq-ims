<?php
// Permission groups for the role editor; each group folds open.
if (!function_exists('renderPermCheckboxes')) {
    function renderPermCheckboxes(array $catalogue, array $selected): void
    {
        echo '<div class="divide-y divide-line border-y border-line">';
        foreach ($catalogue as $group => $perms) {
            $boxes = '';
            $on = 0;
            foreach ($perms as $p) {
                $has = in_array($p['key'], $selected, true);
                $on += $has ? 1 : 0;
                $boxes .= bz_check('perms[]', $p['label'], ['value' => $p['key'], 'checked' => $has]);
            }
            echo bz_disclosure($group . ' (' . $on . ' of ' . count($perms) . ')', '<div class="space-y-1">' . $boxes . '</div>');
        }
        echo '</div>';
    }
}
