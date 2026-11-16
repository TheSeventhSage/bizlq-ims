<?php
// Core gate: runs the shared core's own tests from ../core.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
require dirname(__DIR__, 3) . '/core/tests/core_scenarios.php';
