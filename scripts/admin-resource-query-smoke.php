<?php
/**
 * Smoke checks for resource query contracts.
 *
 * Run from the plugin root:
 * php scripts/admin-resource-query-smoke.php
 */

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}

function get_transient($key) {
    return false;
}

function set_transient($key, $value, $expiration) {
    return true;
}

function get_option($key, $default = false) {
    return $default;
}

function update_option($key, $value, $autoload = null) {
    return true;
}

function wp_json_encode($data) {
    return json_encode($data);
}

function sanitize_text_field($value) {
    return trim((string) $value);
}

class Resource_Taxonomy {
    public static function normalize_service_area_slugs($values) {
        $values = is_array($values) ? $values : array($values);
        $slugs = array();

        foreach ($values as $value) {
            $slug = self::normalize_slug($value);
            if ($slug !== '') {
                $slugs[$slug] = $slug;
            }
        }

        return array_values($slugs);
    }

    public static function normalize_slug($value) {
        $slug = strtolower(trim((string) $value));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        return trim((string) $slug, '-');
    }
}

class SVDP_Resources_Query_Smoke_WPDB {
    public $prefix = 'wp_';
    public $queries = array();

    public function esc_like($text) {
        return addcslashes((string) $text, '_%\\');
    }

    public function prepare($query, ...$args) {
        if (count($args) === 1 && is_array($args[0])) {
            $args = $args[0];
        }

        $index = 0;
        return preg_replace_callback('/%[sd]/', function($matches) use ($args, &$index) {
            $value = isset($args[$index]) ? $args[$index] : null;
            $index++;

            if ($matches[0] === '%d') {
                return (string) (int) $value;
            }

            return "'" . str_replace("'", "''", (string) $value) . "'";
        }, $query);
    }

    public function get_var($query) {
        $this->queries[] = $query;
        return 250;
    }

    public function get_results($query, $output = null) {
        $this->queries[] = $query;
        return array();
    }
}

function svdp_smoke_assert($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

require_once __DIR__ . '/../includes/class-resources-manager.php';

$wpdb = new SVDP_Resources_Query_Smoke_WPDB();

Resources_Manager::get_all_resources(array(
    'q' => 'needle',
    'verification_status' => 'stale',
    'service_area' => 'food assistance'
));

$all_query = end($wpdb->queries);
svdp_smoke_assert(stripos($all_query, 'LIMIT') === false, 'get_all_resources() must not include a LIMIT clause.');
svdp_smoke_assert(strpos($all_query, "verification_status = 'stale'") !== false, 'get_all_resources() must include status filtering.');
svdp_smoke_assert(strpos($all_query, "service_area LIKE '%|food-assistance|%'") !== false, 'get_all_resources() must include service-area filtering.');
svdp_smoke_assert(strpos($all_query, "resource_name LIKE '%needle%'") !== false, 'get_all_resources() must include search filtering.');
svdp_smoke_assert(strpos($all_query, "geography LIKE '%needle%'") !== false, 'get_all_resources() must search admin geography fields.');

$wpdb->queries = array();
Resources_Manager::get_resources_paginated(array(
    'q' => 'needle',
    'per_page' => 5000
));

$paged_query = end($wpdb->queries);
svdp_smoke_assert(strpos($paged_query, 'LIMIT 100 OFFSET 0') !== false, 'get_resources_paginated() must cap per_page at 100.');
svdp_smoke_assert(strpos($paged_query, "resource_name LIKE '%needle%'") !== false, 'get_resources_paginated() must include search filtering.');

echo "Resource query smoke checks passed.\n";
