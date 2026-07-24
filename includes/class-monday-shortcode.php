<?php

/**
 * Shortcode Display Class
 */

class Monday_Resources_Shortcode
{

    const DEFAULT_PER_PAGE = 25;
    private static $snapshot_actions_rendered = false;
    private static $resource_modals_rendered = false;
    private static $organization_datalist_rendered = false;

    public function __construct()
    {
        add_shortcode('monday_resources', array($this, 'display_resources'));
        add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('wp_ajax_filter_resources', array($this, 'filter_resources_ajax'));
        add_action('wp_ajax_nopriv_filter_resources', array($this, 'filter_resources_ajax'));
    }

    /**
     * Enqueue frontend scripts and styles.
     */
    public function enqueue_scripts()
    {
        $post = get_post();
        if (!is_a($post, 'WP_Post') || !has_shortcode($post->post_content, 'monday_resources')) {
            return;
        }

        wp_enqueue_style(
            'monday-resources-modal',
            MONDAY_RESOURCES_PLUGIN_URL . 'assets/css/modal.css',
            array(),
            MONDAY_RESOURCES_VERSION
        );

        wp_enqueue_script(
            'monday-resources-frontend',
            MONDAY_RESOURCES_PLUGIN_URL . 'assets/js/frontend.js',
            array('jquery'),
            MONDAY_RESOURCES_VERSION,
            true
        );

        $request_uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '';
        $share_cap = class_exists('Resource_Snapshot_Manager')
            ? Resource_Snapshot_Manager::issue_share_cap_for_request($request_uri)
            : '';
        $snapshot_cap = function_exists('monday_resources_get_snapshot_capability')
            ? monday_resources_get_snapshot_capability()
            : 'edit_view_resources';
        $manage_cap = function_exists('monday_resources_get_manage_capability')
            ? monday_resources_get_manage_capability()
            : 'manage_options';
        $can_snapshot = current_user_can($snapshot_cap) || current_user_can($manage_cap) || !empty($share_cap);
        $can_inline_edit = self::current_user_can_inline_edit();
        $sms_enabled = class_exists('Resource_Snapshot_Manager') && Resource_Snapshot_Manager::is_sms_configured();
        $sms_provider = class_exists('Resource_Snapshot_Manager') ? Resource_Snapshot_Manager::get_sms_provider() : 'telnyx';
        $sms_provider_label = class_exists('Resource_Snapshot_Manager') ? Resource_Snapshot_Manager::get_sms_provider_label() : 'SMS provider';
        $analytics_enabled = function_exists('monday_resources_is_analytics_capture_enabled')
            ? monday_resources_is_analytics_capture_enabled()
            : false;

        wp_localize_script('monday-resources-frontend', 'mondayResources', array(
            'ajaxurl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('monday_resources_nonce'),
            'serviceAreas' => Resource_Taxonomy::get_service_area_terms(),
            'servicesOffered' => Resource_Taxonomy::get_services_offered_terms(),
            'providerTypes' => Resource_Taxonomy::get_provider_type_terms(),
            'populations' => get_option('resource_target_population_options', array()),
            'perPage' => self::DEFAULT_PER_PAGE,
            'shareCap' => $share_cap,
            'sharedRouteBase' => home_url('/resources/shared/'),
            'canSnapshot' => $can_snapshot,
            'canInlineEdit' => $can_inline_edit,
            'smsEnabled' => $sms_enabled,
            'smsProvider' => $sms_provider,
            'smsProviderLabel' => $sms_provider_label,
            // Backward compatibility for any stale frontend script cache.
            'twilioEnabled' => $sms_enabled,
            'analyticsEnabled' => $analytics_enabled
        ));
    }

    /**
     * Display resources shortcode.
     *
     * @param array $atts
     * @return string
     */
    public function display_resources($atts)
    {
        $atts = shortcode_atts(array(
            'geography' => '',
            'service_type' => ''
        ), $atts);

        $prefilters = $this->build_prefilters_from_shortcode($atts);

        $filters = array_merge($prefilters, array(
            'page' => 1,
            'per_page' => self::DEFAULT_PER_PAGE
        ));

        $result = Resources_Manager::get_resources_paginated($filters);
        $items = isset($result['items']) ? $result['items'] : array();
        $total_count = isset($result['total_count']) ? (int) $result['total_count'] : 0;
        $has_more = (self::DEFAULT_PER_PAGE < $total_count);
        $initial_facets = Resources_Manager::get_resource_filter_facets($filters);
        $allow_inline_edit = self::current_user_can_inline_edit();

        $service_area_terms = Resource_Taxonomy::get_service_area_terms();
        $services_offered_terms = Resource_Taxonomy::get_services_offered_terms();
        $provider_type_terms = Resource_Taxonomy::get_provider_type_terms();
        $population_terms = get_option('resource_target_population_options', array());
        $show_snapshot_actions = !self::$snapshot_actions_rendered;
        if ($show_snapshot_actions) {
            self::$snapshot_actions_rendered = true;
        }
        $show_resource_modals = !self::$resource_modals_rendered;
        if ($show_resource_modals) {
            self::$resource_modals_rendered = true;
        }
        $show_inline_org_datalist = $allow_inline_edit && !self::$organization_datalist_rendered;
        if ($show_inline_org_datalist) {
            self::$organization_datalist_rendered = true;
        }

        ob_start();
?>
        <style>
            body {
                overflow-x: hidden;
            }

            .resources-container {
                --svdp-blue: #0073aa;
                --svdp-blue-dark: #005f8f;
                --resource-ink: #111827;
                --resource-muted: #4b5563;
                --resource-soft: #f8fafc;
                --resource-line: #cfd8e3;
                --resource-line-soft: #e5edf5;
                --resource-focus: #f7c948;
                --resource-card-font: "Segoe UI", system-ui, -apple-system, BlinkMacSystemFont, "Helvetica Neue", Arial, sans-serif;
                max-width: 1200px;
                width: 100%;
                margin: 0 auto;
                padding: 0 20px;
                box-sizing: border-box;
                overflow-x: hidden;
                position: relative;
                font-size: 18px;
                line-height: 1.45;
                color: var(--resource-ink);
                font-family: var(--resource-card-font);
            }

            .resources-container * {
                box-sizing: border-box;
                max-width: 100%;
            }

            .directory-title {
                margin: 0 0 16px;
                font-size: 1.9em;
                color: #1f2933;
            }

            .submit-resource-btn {
                display: inline-block;
                padding: 12px 24px;
                margin-bottom: 20px;
                background-color: #0073aa;
                color: #fff;
                text-decoration: none;
                border-radius: 4px;
                font-weight: 600;
                border: none;
                cursor: pointer;
                font-size: 16px;
                min-height: 44px;
            }

            .submit-resource-btn:hover {
                background-color: #005177;
                color: #fff;
            }

            .snapshot-actions-panel {
                border: 1px solid #dbe1ea;
                border-radius: 10px;
                padding: 14px;
                margin: 4px 0 16px;
                background: #f8fbff;
            }

            .snapshot-actions-panel h3 {
                margin: 0 0 8px;
                font-size: 1.12rem;
                color: #0f172a;
            }

            .snapshot-actions-help {
                margin: 0 0 10px;
                color: #4b5563;
                font-size: 0.96rem;
            }

            .snapshot-actions-grid {
                display: grid;
                gap: 10px;
                grid-template-columns: 1fr;
            }

            .snapshot-actions-grid label {
                display: block;
                font-weight: 600;
                margin-bottom: 4px;
                color: #1f2933;
            }

            .snapshot-actions-grid input {
                width: 100%;
                min-height: 44px;
                border: 2px solid #d2d6dc;
                border-radius: 6px;
                padding: 10px 12px;
                font-size: 16px;
            }

            .snapshot-action-buttons {
                display: grid;
                grid-template-columns: repeat(3, minmax(0, 1fr));
                gap: 8px;
            }

            .snapshot-action-btn {
                min-height: 44px;
                border-radius: 6px;
                border: 2px solid #0073aa;
                background: #0073aa;
                color: #fff;
                font-weight: 600;
                cursor: pointer;
                font-size: 0.95rem;
            }

            .snapshot-action-btn.secondary {
                background: #fff;
                color: #005177;
            }

            .snapshot-action-btn.is-disabled,
            .snapshot-action-btn[disabled].is-disabled {
                background: #f3f4f6;
                color: #6b7280;
                border-color: #d1d5db;
                cursor: not-allowed;
            }

            .snapshot-action-message {
                margin-top: 8px;
                font-size: 0.95rem;
                color: #1f2933;
                min-height: 1.2em;
            }

            .snapshot-action-message.error {
                color: #b91c1c;
            }

            .snapshot-action-message.success {
                color: #166534;
            }

            .service-area-tiles {
                display: grid;
                gap: 10px;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                margin-bottom: 18px;
            }

            .service-area-tile {
                border: 2px solid #d2d6dc;
                border-radius: 10px;
                background: #fff;
                color: #111827;
                text-align: left;
                padding: 12px;
                min-height: 44px;
                font-size: 1rem;
                cursor: pointer;
            }

            .service-area-tile.is-selected {
                border-color: #0073aa;
                background: #e8f3fa;
                color: #005177;
                font-weight: 700;
            }

            .service-area-instructions {
                margin: 4px 0 12px;
                color: #1f2933;
                font-size: 1.08rem;
                font-weight: 700;
                line-height: 1.35;
            }

            .service-area-tile:focus,
            .resources-search input:focus,
            .narrow-results-btn:focus,
            .load-more-btn:focus {
                outline: 3px solid rgba(0, 115, 170, 0.35);
                outline-offset: 1px;
            }

            .resources-search {
                margin: 22px 0 16px;
                padding: 18px;
                border: 2px solid #8aa4b8;
                border-radius: 14px;
                background: #f1f7fb;
                box-shadow: 0 1px 3px rgba(15, 23, 42, 0.08);
            }

            .resources-search label {
                display: block;
                margin-bottom: 10px;
                color: #111827;
                font-size: 1.12rem;
                font-weight: 800;
                line-height: 1.3;
            }

            .resources-search input {
                width: 100%;
                max-width: none;
                min-height: 56px;
                padding: 14px 16px;
                font-size: 1.08rem;
                font-weight: 600;
                color: #111827;
                background: #fff;
                border: 3px solid #334155;
                border-radius: 12px;
                box-shadow: inset 0 1px 2px rgba(15, 23, 42, 0.08);
            }

            .resources-search input::placeholder {
                color: #4b5563;
                opacity: 1;
                font-weight: 500;
            }

            .resources-search input:focus {
                border-color: #005f8f;
                outline: 4px solid rgba(0, 115, 170, 0.28);
                outline-offset: 2px;
            }

            .narrow-results-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-height: 44px;
                padding: 10px 16px;
                border-radius: 6px;
                border: 2px solid #0073aa;
                background: #fff;
                color: #005177;
                font-weight: 600;
                cursor: pointer;
                margin-bottom: 16px;
            }

            .results-count {
                margin: 10px 0;
                color: #4b5563;
                font-size: 1rem;
            }

            .filter-loading {
                display: none;
                margin: 0 0 12px;
                color: #1f2933;
                font-weight: 600;
            }

            .filter-loading.is-visible {
                display: block;
            }

            .resources-grid {
                display: grid;
                grid-template-columns: 1fr;
                gap: 22px;
                margin-top: 20px;
                justify-content: stretch;
                align-items: start;
            }

            @media (min-width: 700px) {
                .resources-grid {
                    grid-template-columns: repeat(2, minmax(0, 1fr));
                }
            }

            @media (min-width: 900px) {
                .service-area-tiles {
                    grid-template-columns: repeat(3, minmax(0, 1fr));
                }
            }

            @media (min-width: 1100px) {
                .resources-grid {
                    grid-template-columns: repeat(3, minmax(0, 1fr));
                }
            }

            @media (min-width: 1500px) {
                .resources-grid {
                    grid-template-columns: repeat(4, minmax(0, 1fr));
                }
            }

            @media (min-width: 1900px) {
                .resources-grid {
                    grid-template-columns: repeat(5, minmax(0, 1fr));
                }
            }

            .svdp-badge {
                display: inline-flex;
                align-items: center;
                min-height: 34px;
                background-color: #eaf6fb;
                color: #064e6b;
                border: 2px solid #93c5d8;
                padding: 6px 12px;
                border-radius: 999px;
                font-size: 0.9rem;
                font-weight: 800;
                letter-spacing: 0.02em;
                line-height: 1.2;
            }

            .partner-divider {
                grid-column: 1 / -1;
                margin: 30px 0;
                padding: 15px 10px;
                border-top: 3px solid #0073aa;
                border-bottom: 3px solid #0073aa;
                text-align: center;
                font-size: 1.2em;
                font-weight: 600;
                color: #0073aa;
                background-color: #f8f9fa;
            }

            #svdp-resources-directory .resources-grid > .resource-card {
                border: 1px solid #cbd5e1 !important;
                border-left: 8px solid #0073aa !important;
                border-radius: 18px !important;
                background: #fff !important;
                box-shadow: 0 2px 8px rgba(15, 23, 42, 0.12) !important;
                transition: box-shadow 0.2s ease;
                width: 100% !important;
                max-width: 100% !important;
                padding: 0 !important;
                margin: 0 !important;
                overflow: hidden;
                overflow-wrap: break-word;
                word-wrap: break-word;
                font-family: var(--resource-card-font) !important;
                color: #0f172a !important;
                line-height: 1.45 !important;
            }

            #svdp-resources-directory .resources-grid > .resource-card:hover {
                box-shadow: 0 2px 8px rgba(15, 23, 42, 0.12) !important;
            }

            .resource-card.is-unavailable {
                background: #f9fafb;
                border-color: #9ca3af;
                border-left-color: #6b7280;
            }

            #svdp-resources-directory .resource-card > .resource-card-inner {
                padding: 24px !important;
                margin: 0 !important;
            }

            .resource-status-row,
            .resource-badges {
                display: flex;
                flex-wrap: wrap;
                gap: 10px;
                margin-bottom: 16px;
            }

            .resource-unavailable-badge {
                display: inline-flex;
                align-items: center;
                min-height: 34px;
                background: #fff4f4;
                color: #7f1d1d;
                border: 2px solid #b91c1c;
                border-radius: 999px;
                padding: 6px 12px;
                font-size: 0.9rem;
                font-weight: 800;
                text-transform: uppercase;
                letter-spacing: 0.02em;
                line-height: 1.2;
            }

            #svdp-resources-directory .resource-card .resource-card-header {
                border: 0 !important;
                border-bottom: 4px solid #0073aa !important;
                padding: 0 0 14px !important;
                margin: 0 0 18px !important;
                background: transparent !important;
            }

            #svdp-resources-directory .resource-card .resource-organization {
                margin: 0 !important;
                padding: 0 !important;
                border: 0 !important;
                background: transparent !important;
                font-family: var(--resource-card-font) !important;
                font-style: normal !important;
                font-size: clamp(1.55rem, 2.5vw, 2rem) !important;
                line-height: 1.15 !important;
                color: #1e293b !important;
                font-weight: 750 !important;
                letter-spacing: normal !important;
                text-transform: none !important;
            }

            #svdp-resources-directory .resource-card h3.program-name {
                margin: 8px 0 0 !important;
                padding: 0 !important;
                border: 0 !important;
                background: transparent !important;
                font-family: var(--resource-card-font) !important;
                font-size: clamp(1.85rem, 3vw, 2.35rem) !important;
                line-height: 1.12 !important;
                color: #0f172a !important;
                font-weight: 850 !important;
                letter-spacing: -0.02em !important;
                text-transform: none !important;
            }

            @media (min-width: 769px) {
                #svdp-resources-directory .resource-card .resource-organization {
                    font-size: clamp(1.3175rem, 2.125vw, 1.7rem) !important;
                }

                #svdp-resources-directory .resource-card h3.program-name {
                    font-size: clamp(1.5725rem, 2.55vw, 1.9975rem) !important;
                }
            }

            .resource-section {
                margin-top: 28px;
            }

            .resource-card-header+.resource-section {
                margin-top: 0;
            }

            .resource-section-heading {
                margin: 0 0 14px;
                padding-bottom: 8px;
                border-bottom: 2px solid var(--resource-line-soft);
                font-size: 1.28rem;
                color: #1f2937;
                line-height: 1.2;
            }

            #svdp-resources-directory .resource-card .resource-field-grid {
                display: grid;
                grid-template-columns: 1fr !important;
                gap: 14px !important;
            }

            #svdp-resources-directory .resource-card .resource-field {
                background: #f8fafc !important;
                border: 1px solid #e2e8f0 !important;
                border-radius: 14px !important;
                padding: 14px 16px !important;
                min-height: 0 !important;
                margin: 0 !important;
            }

            #svdp-resources-directory .resource-card .resource-field.resource-phone,
            #svdp-resources-directory .resource-card .resource-field.resource-website {
                border: 1px solid #e2e8f0 !important;
                background: #f8fafc !important;
            }

            #svdp-resources-directory .resource-card .resource-field-label {
                display: block;
                margin: 0 0 5px !important;
                color: #475569 !important;
                font-family: var(--resource-card-font) !important;
                font-size: 0.82rem !important;
                font-weight: 850 !important;
                letter-spacing: 0.055em !important;
                text-transform: uppercase !important;
                line-height: normal !important;
            }

            #svdp-resources-directory .resource-card .resource-field-value {
                color: #0f172a !important;
                font-family: var(--resource-card-font) !important;
                font-size: 1.15rem !important;
                line-height: 1.4 !important;
                word-wrap: break-word;
                overflow-wrap: break-word;
                word-break: break-word;
            }

            #svdp-resources-directory .resource-card .resource-phone .resource-field-value {
                font-size: 1.25rem !important;
                font-weight: 750 !important;
            }

            .resource-field-value a {
                color: var(--svdp-blue-dark);
                text-decoration: underline;
                text-decoration-thickness: 2px;
                text-underline-offset: 3px;
                font-weight: 800;
                word-break: break-word;
                overflow-wrap: break-word;
            }

            .resource-field-value a:hover,
            .resource-field-value a:focus-visible {
                color: #003f5f;
                outline: 3px solid var(--resource-focus);
                outline-offset: 3px;
            }

            .resource-hours {
                margin: 0;
            }

            .hours-special-flag {
                display: inline-block;
                padding: 8px 12px;
                background-color: #f0f0f0;
                border-radius: 4px;
                font-weight: 600;
                margin: 5px 0;
                font-size: 0.95em;
            }

            .hours-24-7 {
                background-color: #d4edda;
                color: #155724;
            }

            .hours-closed {
                background-color: #f8d7da;
                color: #721c24;
            }

            .hours-breakdown {
                line-height: 1.8;
            }

            .hours-section {
                margin: 10px 0;
            }

            .hours-section strong {
                display: block;
                margin-bottom: 4px;
                color: #444;
            }

            .hours-notes {
                margin-top: 10px;
                padding-top: 8px;
                border-top: 1px dashed #ddd;
                font-size: 0.9em;
                color: #666;
            }

            .resource-details-hidden {
                display: none;
                margin-top: 24px;
            }

            .resource-details-hidden[aria-hidden="false"] {
                display: block;
            }

            #svdp-resources-directory .resource-card .resource-actions {
                display: flex;
                flex-wrap: wrap;
                gap: 12px !important;
                margin: 22px 0 0 !important;
                padding: 0 !important;
                border: 0 !important;
            }

            #svdp-resources-directory .resource-card .resource-toggle-button {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-height: 48px !important;
                padding: 10px 16px !important;
                border-radius: 12px !important;
                border: 2px solid #0073aa !important;
                background: #0073aa !important;
                color: #fff !important;
                cursor: pointer;
                font-family: var(--resource-card-font) !important;
                font-size: 1rem !important;
                font-weight: 800 !important;
                line-height: normal !important;
                text-decoration: none !important;
                text-transform: none !important;
                box-shadow: none !important;
            }

            .resource-inline-edit-toggle {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-height: 52px;
                padding: 12px 18px;
                border-radius: 12px;
                border: 2px solid var(--svdp-blue);
                background: #fff;
                color: var(--svdp-blue-dark);
                text-decoration: none;
                cursor: pointer;
                font-size: 1rem;
                font-weight: 850;
                line-height: 1.2;
            }

            .resource-inline-edit-panel {
                display: none;
                flex-basis: 100%;
                margin-top: 6px;
                padding: 12px;
                border: 1px solid #dbe1ea;
                border-radius: 8px;
                background: #f9fbff;
            }

            .resource-inline-edit-panel.is-open {
                display: block;
            }

            .inline-edit-row {
                margin-bottom: 10px;
            }

            .inline-edit-row label {
                display: block;
                font-weight: 600;
                margin-bottom: 4px;
                color: #1f2933;
            }

            .inline-edit-row input[type="text"],
            .inline-edit-row input[type="url"],
            .inline-edit-row input[type="email"],
            .inline-edit-row input[type="tel"],
            .inline-edit-row select,
            .inline-edit-row textarea {
                width: 100%;
                min-height: 40px;
                border: 1px solid #d1d5db;
                border-radius: 6px;
                padding: 8px 10px;
                font-size: 15px;
            }

            .inline-edit-row textarea {
                min-height: 88px;
                resize: vertical;
            }

            .inline-service-area-list {
                max-height: 180px;
                overflow-y: auto;
                border: 1px solid #d1d5db;
                border-radius: 6px;
                background: #fff;
                padding: 8px;
            }

            .inline-service-area-option {
                display: flex;
                align-items: center;
                gap: 8px;
                margin: 4px 0;
                font-size: 14px;
            }

            .inline-service-area-option input[type="checkbox"] {
                width: auto;
                min-height: 0;
                margin: 0;
                padding: 0;
            }

            .inline-edit-actions {
                display: flex;
                gap: 8px;
                margin-top: 6px;
            }

            .inline-edit-actions button {
                min-height: 40px;
                border-radius: 6px;
                border: none;
                cursor: pointer;
                padding: 8px 12px;
                font-weight: 600;
            }

            .inline-edit-save {
                background: #0073aa;
                color: #fff;
            }

            .inline-edit-cancel {
                background: #e5e7eb;
                color: #111827;
            }

            .inline-edit-message {
                margin-top: 8px;
                font-size: 0.92rem;
                min-height: 1.2em;
                color: #1f2933;
            }

            .inline-edit-message.error {
                color: #b91c1c;
            }

            .inline-edit-message.success {
                color: #166534;
            }

            #svdp-resources-directory .resource-card .resource-report-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                min-height: 48px !important;
                padding: 10px 16px !important;
                border-radius: 12px !important;
                border: 2px solid #0073aa !important;
                background: #fff !important;
                color: #005f8f !important;
                cursor: pointer;
                font-family: var(--resource-card-font) !important;
                font-size: 1rem !important;
                font-weight: 800 !important;
                line-height: normal !important;
                text-decoration: none !important;
                text-transform: none !important;
                box-shadow: none !important;
            }

            #svdp-resources-directory .resource-card .resource-toggle-button:hover,
            #svdp-resources-directory .resource-card .resource-toggle-button:focus-visible,
            .resource-inline-edit-toggle:hover,
            .resource-inline-edit-toggle:focus-visible,
            #svdp-resources-directory .resource-card .resource-report-btn:hover,
            #svdp-resources-directory .resource-card .resource-report-btn:focus-visible {
                outline: 3px solid #f7c948 !important;
                outline-offset: 3px !important;
            }

            #svdp-resources-directory .resource-card .resource-toggle-button:hover,
            #svdp-resources-directory .resource-card .resource-toggle-button:focus-visible {
                background: #005f8f !important;
            }

            #svdp-resources-directory .resource-card .resource-report-btn:hover,
            #svdp-resources-directory .resource-card .resource-report-btn:focus-visible {
                background: #eaf6fb !important;
            }

            .resource-verification-status {
                margin: 10px 0;
            }

            .verification-badge {
                display: inline-flex;
                align-items: center;
                min-height: 34px;
                padding: 6px 12px;
                border-radius: 999px;
                font-size: 0.9rem;
                font-weight: 800;
                letter-spacing: 0.02em;
                line-height: 1.2;
            }

            .verification-badge.fresh {
                background-color: #eef8f0;
                color: #22543d;
                border: 2px solid #2f855a;
            }

            .verification-badge.aging {
                background-color: #fff8e6;
                color: #7c4a03;
                border: 2px solid #b7791f;
            }

            .verification-badge.stale {
                background-color: #f3f4f6;
                color: #374151;
                border: 2px solid #d1d5db;
            }

            .verification-badge.unverified {
                background-color: #f3f4f6;
                color: #374151;
                border: 2px solid #d1d5db;
            }

            .no-results {
                grid-column: 1 / -1;
                text-align: center;
                padding: 40px;
                color: #666;
                font-size: 1.1em;
            }

            .load-more-wrap {
                margin-top: 20px;
                text-align: center;
            }

            .load-more-btn {
                min-height: 44px;
                border: 2px solid #0073aa;
                background: #0073aa;
                color: #fff;
                border-radius: 6px;
                padding: 10px 16px;
                font-size: 1rem;
                font-weight: 600;
                cursor: pointer;
            }

            .load-more-btn[disabled] {
                opacity: 0.6;
                cursor: not-allowed;
            }

            .narrow-sheet {
                display: none;
                position: fixed;
                left: 0;
                right: 0;
                bottom: 0;
                z-index: 100001;
                background: rgba(15, 23, 42, 0.5);
                height: 100%;
                align-items: flex-end;
            }

            .narrow-sheet.is-open {
                display: flex;
            }

            .narrow-sheet-panel {
                background: #fff;
                border-radius: 12px 12px 0 0;
                width: 100%;
                max-height: 90vh;
                overflow-y: auto;
                padding: 16px;
            }

            .narrow-sheet-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                margin-bottom: 8px;
            }

            .narrow-sheet-title {
                margin: 0;
                font-size: 1.25rem;
                color: #111827;
            }

            .sheet-close-btn {
                min-height: 44px;
                border: none;
                background: transparent;
                color: #374151;
                font-size: 1rem;
                cursor: pointer;
            }

            .sheet-section {
                margin: 12px 0;
                border-top: 1px solid #e5e7eb;
                padding-top: 12px;
            }

            .sheet-section h4 {
                margin: 0 0 8px;
                color: #111827;
            }

            .sheet-search {
                width: 100%;
                min-height: 44px;
                padding: 10px;
                border: 1px solid #d1d5db;
                border-radius: 6px;
                margin-bottom: 8px;
                font-size: 16px;
            }

            .sheet-option-list {
                display: grid;
                gap: 6px;
                max-height: 220px;
                overflow-y: auto;
                padding-right: 6px;
            }

            .sheet-option {
                display: flex;
                align-items: center;
                gap: 8px;
                min-height: 44px;
                padding: 6px 8px;
                border-radius: 6px;
                border: 1px solid #e5e7eb;
            }

            .sheet-option input {
                width: 20px;
                height: 20px;
                margin: 0;
            }

            .sheet-provider-toggle {
                width: 100%;
                min-height: 44px;
                border: none;
                text-align: left;
                background: #f3f4f6;
                color: #111827;
                border-radius: 6px;
                padding: 10px;
                font-weight: 600;
                cursor: pointer;
            }

            .sheet-provider-content {
                margin-top: 8px;
                display: none;
            }

            .sheet-provider-content.is-open {
                display: block;
            }

            .sheet-actions {
                display: flex;
                gap: 8px;
                margin-top: 14px;
            }

            .sheet-actions button {
                flex: 1;
                min-height: 44px;
                border-radius: 6px;
                border: none;
                font-size: 1rem;
                cursor: pointer;
            }

            .sheet-clear-btn {
                background: #e5e7eb;
                color: #111827;
            }

            .sheet-apply-btn {
                background: #0073aa;
                color: #fff;
            }

            .selection-warning {
                margin-top: 6px;
                color: #b45309;
                font-size: 0.95rem;
                display: none;
            }

            .selection-warning.is-visible {
                display: block;
            }

            @media (max-width: 768px) {
                .resources-container {
                    padding: 0 12px;
                    font-size: 17px;
                }

                .resources-grid {
                    gap: 10px;
                }

                .resources-search {
                    padding: 14px;
                    margin: 18px 0 14px;
                }

                .resources-search input {
                    min-height: 52px;
                    font-size: 1rem;
                }

                .resource-card-inner,
                .card-inner {
                    padding: 20px;
                }

                .resource-field-grid {
                    grid-template-columns: 1fr;
                }

                .resource-actions {
                    flex-direction: column;
                }

                .resource-toggle-button,
                .resource-inline-edit-toggle,
                .resource-report-btn {
                    width: 100%;
                }

                .snapshot-action-buttons {
                    grid-template-columns: 1fr;
                }
            }
        </style>

        <div class="resources-container" id="svdp-resources-directory" data-prefilters="<?php echo esc_attr(wp_json_encode($prefilters)); ?>" data-initial-facets="<?php echo esc_attr(wp_json_encode($initial_facets)); ?>">
            <h2 class="directory-title">Community Resource Database</h2>

            <p class="service-area-instructions" id="service-area-instructions">
                Select one or more categories to filter the results.
            </p>

            <div class="service-area-tiles" id="service-area-tiles">
                <?php foreach ($service_area_terms as $slug => $label): ?>
                    <button type="button" class="service-area-tile" data-service-area="<?php echo esc_attr($slug); ?>">
                        <?php echo esc_html($label); ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <div class="resources-search">
                <label for="resource-search">Search (Optional)</label>
                <input type="text" id="resource-search" placeholder="Type what you're looking for (e.g., trustee, rent help, food)..." autocomplete="off">
            </div>

            <button type="button" class="narrow-results-btn" id="narrow-results-btn">Narrow Results</button>

            <div class="filter-loading" id="resources-filter-loading" aria-live="polite">Updating results...</div>

            <div class="results-count" id="results-count">
                Showing <span id="visible-count"><?php echo esc_html((string) min(self::DEFAULT_PER_PAGE, $total_count)); ?></span> of <span id="total-count"><?php echo esc_html((string) $total_count); ?></span> resources
            </div>

            <button class="submit-resource-btn" onclick="openSubmitResourceModal()">Submit a New Resource</button>

            <div class="resources-grid" id="resources-grid">
                <?php echo self::render_resources_grid_html($items, 0, array('allow_inline_edit' => $allow_inline_edit)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                ?>
            </div>

            <div class="load-more-wrap">
                <button
                    type="button"
                    class="load-more-btn"
                    id="resources-load-more"
                    <?php echo !$has_more ? 'style="display:none"' : ''; ?>>
                    Load More
                </button>
            </div>

            <div class="narrow-sheet" id="narrow-sheet" aria-hidden="true">
                <div class="narrow-sheet-panel" role="dialog" aria-label="Narrow results">
                    <div class="narrow-sheet-header">
                        <h3 class="narrow-sheet-title">Narrow Results</h3>
                        <button type="button" class="sheet-close-btn" id="narrow-sheet-close">Close</button>
                    </div>

                    <div class="sheet-section">
                        <h4>Services Offered</h4>
                        <input type="text" class="sheet-search" id="services-offered-search" placeholder="Search services offered...">
                        <div class="sheet-option-list" id="services-offered-options">
                            <?php foreach ($services_offered_terms as $slug => $label): ?>
                                <label class="sheet-option" data-filter-text="<?php echo esc_attr(strtolower($label)); ?>" data-facet-value="<?php echo esc_attr($slug); ?>">
                                    <input type="checkbox" value="<?php echo esc_attr($slug); ?>" class="services-offered-input">
                                    <span><?php echo esc_html($label); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="sheet-section">
                        <h4>Target Population</h4>
                        <input type="text" class="sheet-search" id="population-search" placeholder="Search population...">
                        <div class="sheet-option-list" id="population-options">
                            <?php foreach ($population_terms as $population): ?>
                                <label class="sheet-option" data-filter-text="<?php echo esc_attr(strtolower($population)); ?>" data-facet-value="<?php echo esc_attr(strtolower($population)); ?>">
                                    <input type="checkbox" value="<?php echo esc_attr($population); ?>" class="population-input">
                                    <span><?php echo esc_html($population); ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="sheet-section">
                        <button type="button" class="sheet-provider-toggle" id="provider-type-toggle">System Type (rare)</button>
                        <div class="sheet-provider-content" id="provider-type-content">
                            <div class="sheet-option-list">
                                <label class="sheet-option">
                                    <input type="radio" name="provider_type" value="" class="provider-type-input" checked>
                                    <span>Any System Type</span>
                                </label>
                                <?php foreach ($provider_type_terms as $slug => $label): ?>
                                    <label class="sheet-option" data-facet-value="<?php echo esc_attr($slug); ?>">
                                        <input type="radio" name="provider_type" value="<?php echo esc_attr($slug); ?>" class="provider-type-input">
                                        <span><?php echo esc_html($label); ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="sheet-actions">
                        <button type="button" class="sheet-clear-btn" id="narrow-clear-btn">Clear</button>
                        <button type="button" class="sheet-apply-btn" id="narrow-apply-btn">Apply</button>
                    </div>
                </div>
            </div>

            <?php if ($show_snapshot_actions): ?>
                <div class="snapshot-actions-panel" id="snapshot-actions-panel">
                    <h3>Share This Resource List</h3>
                    <p class="snapshot-actions-help">Create a shareable snapshot of the currently visible resources, then print, email, or text it.</p>
                    <div class="snapshot-actions-grid">
                        <div>
                            <label for="snapshot-neighbor-name">Neighbor Name</label>
                            <input type="text" id="snapshot-neighbor-name" placeholder="Neighbor name">
                        </div>
                        <div>
                            <label for="snapshot-contact-value">Email or Mobile (for Email/Text)</label>
                            <input type="text" id="snapshot-contact-value" placeholder="name@example.com or (260) 555-1234">
                        </div>
                        <div class="snapshot-action-buttons">
                            <button type="button" class="snapshot-action-btn secondary" id="snapshot-print-btn">Print</button>
                            <button type="button" class="snapshot-action-btn" id="snapshot-email-btn">Email</button>
                            <button type="button" class="snapshot-action-btn" id="snapshot-text-btn">Text This List</button>
                        </div>
                    </div>
                    <div id="snapshot-action-message" class="snapshot-action-message" aria-live="polite"></div>
                </div>
            <?php endif; ?>

        </div>

        <?php if ($show_inline_org_datalist): ?>
            <datalist id="resource-inline-org-suggestions"></datalist>
        <?php endif; ?>

        <?php
        if ($show_resource_modals) {
            include MONDAY_RESOURCES_PLUGIN_DIR . 'templates/report-issue-modal.php';
            include MONDAY_RESOURCES_PLUGIN_DIR . 'templates/submit-resource-modal.php';
        }
        ?>

        <script>
            function toggleDetails(index) {
                const details = document.getElementById('details-' + index);
                const button = document.getElementById('toggle-' + index);

                if (!details || !button) {
                    return;
                }

                if (details.style.display === 'none' || details.style.display === '') {
                    details.style.display = 'block';
                    details.setAttribute('aria-hidden', 'false');
                    button.setAttribute('aria-expanded', 'true');
                    button.textContent = 'Hide Details';
                } else {
                    details.style.display = 'none';
                    details.setAttribute('aria-hidden', 'true');
                    button.setAttribute('aria-expanded', 'false');
                    button.textContent = 'Show Full Details';
                }
            }
        </script>
        <?php

        return ob_get_clean();
    }

    /**
     * Shared renderer for resource card grid HTML.
     *
     * @param array $items
     * @param int $render_offset
     * @param array $options
     * @return string
     */
    public static function render_resources_grid_html($items, $render_offset = 0, $options = array())
    {
        $always_visible = self::get_always_visible_fields();
        $hidden_details = self::get_hidden_details_fields();
        $options = wp_parse_args($options, array(
            'shared_snapshot' => false,
            'allow_inline_edit' => false
        ));
        $is_shared_snapshot = !empty($options['shared_snapshot']);
        $allow_inline_edit = !$is_shared_snapshot && !empty($options['allow_inline_edit']);
        $inline_service_area_terms = $allow_inline_edit ? Resource_Taxonomy::get_service_area_terms() : array();
        $inline_provider_type_terms = $allow_inline_edit ? Resource_Taxonomy::get_provider_type_terms() : array();

        if (empty($items)) {
            return '<div class="no-results">No resources found for the selected filters.</div>';
        }

        ob_start();

        $previous_was_svdp = true;
        foreach ($items as $index => $item):
            $render_index = $render_offset + $index;
            $is_svdp = !empty($item['is_svdp']) && (int) $item['is_svdp'] === 1;

            if ($previous_was_svdp && !$is_svdp): ?>
                <div class="partner-divider">Community Resources</div>
            <?php
            endif;
            $previous_was_svdp = $is_svdp;

            $searchable_text = strtolower((string) $item['resource_name']);
            foreach ($item as $key => $value) {
                if (!is_numeric($key) && !in_array($key, array('id', 'created_at', 'updated_at', 'status'), true)) {
                    $searchable_text .= ' ' . strtolower((string) $value);
                }
            }

            $service_area_labels = self::get_service_area_labels_for_display($item);
            $services_offered_labels = self::get_services_offered_labels_for_display($item);
            $services_offered_input = implode(', ', $services_offered_labels);
            $combined_services = trim(strtolower(implode(' ', $service_area_labels) . ' ' . implode(' ', $services_offered_labels)));
            $target_population = !empty($item['target_population']) ? strtolower((string) $item['target_population']) : '';
            $resource_id = isset($item['id']) ? (int) $item['id'] : 0;
            $service_area_slugs = isset($item['service_area'])
                ? Resource_Taxonomy::normalize_service_area_slugs(Resource_Taxonomy::parse_pipe_slugs($item['service_area']))
                : array();
            $provider_type_slug = isset($item['provider_type']) ? Resource_Taxonomy::normalize_provider_type_slug($item['provider_type']) : '';
            $is_unavailable = $is_shared_snapshot && (
                !empty($item['_snapshot_unavailable']) ||
                (isset($item['status']) && (string) $item['status'] !== 'active')
            );
            $card_classes = 'resource-card' . ($is_unavailable ? ' is-unavailable' : '');
            ?>
            <div class="<?php echo esc_attr($card_classes); ?>" data-resource-id="<?php echo esc_attr((string) $resource_id); ?>" data-search="<?php echo esc_attr($searchable_text); ?>" data-category="<?php echo esc_attr($combined_services); ?>" data-audience="<?php echo esc_attr($target_population); ?>" data-is-svdp="<?php echo $is_svdp ? '1' : '0'; ?>">
                <div class="resource-card-inner card-inner">
                    <?php
                    $status = !empty($item['verification_status']) ? $item['verification_status'] : 'unverified';
                    $verified_date = !empty($item['last_verified_date']) ? $item['last_verified_date'] : null;
                    $relative_time = $verified_date ? human_time_diff(strtotime($verified_date), current_time('timestamp')) : '';
                    ?>
                    <div class="resource-status-row">
                        <?php if ($is_unavailable): ?>
                            <span class="resource-unavailable-badge">No longer available</span>
                        <?php endif; ?>
                        <?php if ($is_svdp): ?>
                            <span class="svdp-badge resource-badge">SVdP Resource</span>
                        <?php endif; ?>

                        <?php if ($status === 'fresh' && $verified_date): ?>
                            <span class="verification-badge fresh">&#10003; Verified <?php echo esc_html($relative_time); ?> ago</span>
                        <?php elseif ($status === 'aging' && $verified_date): ?>
                            <span class="verification-badge aging">&#9888; Last verified <?php echo esc_html($relative_time); ?> ago</span>
                        <?php elseif ($status === 'stale' && $verified_date): ?>
                            <span class="verification-badge stale">&#9888; Information may be outdated (verified <?php echo esc_html($relative_time); ?> ago)</span>
                        <?php else: ?>
                            <span class="verification-badge unverified">Not yet verified</span>
                        <?php endif; ?>
                    </div>

                    <header class="resource-card-header card-header">
                        <?php if (!empty($item['organization'])): ?>
                            <?php $org_value = $is_unavailable ? esc_html((string) $item['organization']) : Resources_Manager::format_column_value($item['organization']); ?>
                            <p class="resource-organization organization-name"><?php echo $org_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                                                                ?></p>
                        <?php endif; ?>

                        <h3 class="program-name"><?php echo esc_html($item['resource_name']); ?></h3>
                    </header>

                    <section class="resource-section" aria-label="Resource information">
                        <div class="resource-field-grid">
                            <?php foreach ($always_visible as $field_name => $label): ?>
                                <?php
                                $field_value = self::get_field_value_for_display($item, $field_name);
                                if ($field_value === '') {
                                    continue;
                                }

                                if ($field_name === 'phone' && !$is_unavailable) {
                                    $formatted_value = Resources_Manager::format_column_value($field_value);
                                } else {
                                    $formatted_value = esc_html($field_value);
                                }
                                $field_classes = self::get_resource_field_classes($field_name);
                                ?>
                                <div class="<?php echo esc_attr($field_classes); ?>">
                                    <span class="resource-field-label"><?php echo esc_html($label); ?>:</span>
                                    <span class="resource-field-value">
                                        <?php echo $formatted_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                        ?>
                                        <?php if ($field_name === 'phone' && !empty($item['phone_extension'])): ?>
                                            <span style="font-style: italic; font-size: 0.8em; white-space: nowrap;">ext <?php echo esc_html($item['phone_extension']); ?></span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <div class="resource-details-hidden" id="details-<?php echo esc_attr((string) $render_index); ?>" aria-hidden="true">
                        <?php foreach ($hidden_details as $section): ?>
                            <?php
                            $has_content = false;
                            foreach ($section['fields'] as $field_name => $label) {
                                if (self::get_field_value_for_display($item, $field_name) !== '') {
                                    $has_content = true;
                                    break;
                                }
                            }

                            if (!$has_content) {
                                continue;
                            }
                            ?>

                            <section class="resource-section">
                                <h4 class="resource-section-heading"><?php echo esc_html($section['label']); ?></h4>
                                <div class="resource-field-grid single">

                                    <?php foreach ($section['fields'] as $field_name => $label): ?>
                                        <?php
                                        if ($field_name === 'organization') {
                                            continue;
                                        }

                                        if ($field_name === 'hours_of_operation') {
                                            $hours_data = Resource_Hours_Manager::get_hours($item['id']);
                                            if ($hours_data) {
                                        ?>
                                                <div class="<?php echo esc_attr(self::get_resource_field_classes($field_name) . ' resource-hours'); ?>">
                                                    <span class="resource-field-label"><?php echo esc_html($label); ?>:</span>
                                                    <div class="resource-field-value">
                                                        <?php if (!empty($hours_data['flags']['is_24_7'])): ?>
                                                            <div class="hours-special-flag hours-24-7">Open 24/7</div>
                                                        <?php elseif (!empty($hours_data['flags']['is_by_appointment'])): ?>
                                                            <div class="hours-special-flag">By Appointment Only</div>
                                                        <?php elseif (!empty($hours_data['flags']['is_call_for_availability'])): ?>
                                                            <div class="hours-special-flag">Call for Availability</div>
                                                        <?php elseif (!empty($hours_data['flags']['is_currently_closed'])): ?>
                                                            <div class="hours-special-flag hours-closed">Currently Closed</div>
                                                        <?php else: ?>
                                                            <div class="hours-breakdown">
                                                                <?php if (!empty($hours_data['office_hours'])): ?>
                                                                    <div class="hours-section">
                                                                        <strong>Office Hours:</strong>
                                                                        <?php echo Resource_Hours_Manager::format_hours_display($hours_data['office_hours'], 'compact'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                                                        ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                                <?php if (!empty($hours_data['service_hours'])): ?>
                                                                    <div class="hours-section">
                                                                        <strong>Service Hours:</strong>
                                                                        <?php echo Resource_Hours_Manager::format_hours_display($hours_data['service_hours'], 'compact'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                                                        ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </div>
                                                </div>
                                            <?php
                                            } elseif (!empty($item[$field_name])) {
                                            ?>
                                                <div class="<?php echo esc_attr(self::get_resource_field_classes($field_name)); ?>">
                                                    <span class="resource-field-label"><?php echo esc_html($label); ?>:</span>
                                                    <span class="resource-field-value"><?php echo esc_html($item[$field_name]); ?></span>
                                                </div>
                                        <?php
                                            }
                                            continue;
                                        }

                                        $display_value = self::get_field_value_for_display($item, $field_name);
                                        if ($display_value === '') {
                                            continue;
                                        }

                                        if (in_array($field_name, array('documents_required', 'other_eligibility'), true)) {
                                            $formatted_value = Resources_Manager::format_as_list($display_value);
                                        } else {
                                            $formatted_value = Resources_Manager::format_column_value($display_value);
                                        }
                                        if ($is_unavailable) {
                                            $formatted_value = self::strip_links($formatted_value);
                                        }
                                        ?>
                                        <div class="<?php echo esc_attr(self::get_resource_field_classes($field_name)); ?>">
                                            <span class="resource-field-label"><?php echo esc_html($label); ?>:</span>
                                            <div class="resource-field-value"><?php echo $formatted_value; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                                                                ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </section>
                        <?php endforeach; ?>
                    </div>

                    <div class="resource-actions resource-toggle">
                        <button
                            class="resource-toggle-button"
                            onclick="toggleDetails(<?php echo esc_attr((string) $render_index); ?>)"
                            id="toggle-<?php echo esc_attr((string) $render_index); ?>"
                            aria-expanded="false"
                            aria-controls="details-<?php echo esc_attr((string) $render_index); ?>">
                            Show Full Details
                        </button>
                        <?php if ($allow_inline_edit): ?>
                            <button
                                type="button"
                                class="resource-inline-edit-toggle"
                                data-target-id="inline-edit-panel-<?php echo esc_attr((string) $render_index); ?>"
                                aria-expanded="false"
                                aria-controls="inline-edit-panel-<?php echo esc_attr((string) $render_index); ?>">
                                Inline Edit
                            </button>
                            <div
                                class="resource-inline-edit-panel"
                                id="inline-edit-panel-<?php echo esc_attr((string) $render_index); ?>"
                                data-resource-id="<?php echo esc_attr((string) $resource_id); ?>"
                                aria-hidden="true">
                                <div class="inline-edit-row">
                                    <label>Resource Name</label>
                                    <input type="text" class="inline-edit-resource-name" value="<?php echo esc_attr(isset($item['resource_name']) ? (string) $item['resource_name'] : ''); ?>">
                                </div>
                                <div class="inline-edit-row">
                                    <label>Organization</label>
                                    <input type="text" class="inline-edit-organization" list="resource-inline-org-suggestions" autocomplete="off" value="<?php echo esc_attr(isset($item['organization']) ? (string) $item['organization'] : ''); ?>">
                                </div>
                                <div class="inline-edit-row">
                                    <label>Service Areas</label>
                                    <div class="inline-service-area-list">
                                        <?php foreach ($inline_service_area_terms as $slug => $label): ?>
                                            <label class="inline-service-area-option">
                                                <input
                                                    type="checkbox"
                                                    class="inline-edit-service-area"
                                                    value="<?php echo esc_attr($slug); ?>"
                                                    <?php checked(in_array($slug, $service_area_slugs, true)); ?>>
                                                <span><?php echo esc_html($label); ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                                <div class="inline-edit-row">
                                    <label>Services Offered (comma-separated labels)</label>
                                    <input type="text" class="inline-edit-services-offered" value="<?php echo esc_attr($services_offered_input); ?>">
                                </div>
                                <div class="inline-edit-row">
                                    <label>System Type</label>
                                    <select class="inline-edit-provider-type">
                                        <option value="">Any System Type</option>
                                        <?php foreach ($inline_provider_type_terms as $slug => $label): ?>
                                            <option value="<?php echo esc_attr($slug); ?>" <?php selected($slug, $provider_type_slug); ?>><?php echo esc_html($label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="inline-edit-row">
                                    <label>Phone</label>
                                    <input type="text" class="inline-edit-phone" value="<?php echo esc_attr(isset($item['phone']) ? (string) $item['phone'] : ''); ?>">
                                </div>
                                <div class="inline-edit-row">
                                    <label>Email</label>
                                    <input type="text" class="inline-edit-email" value="<?php echo esc_attr(isset($item['email']) ? (string) $item['email'] : ''); ?>">
                                </div>
                                <div class="inline-edit-row">
                                    <label>Website</label>
                                    <input type="text" class="inline-edit-website" value="<?php echo esc_attr(isset($item['website']) ? (string) $item['website'] : ''); ?>">
                                </div>
                                <div class="inline-edit-row">
                                    <label>Notes & Tips</label>
                                    <textarea class="inline-edit-notes-and-tips"><?php echo esc_textarea(isset($item['notes_and_tips']) ? (string) $item['notes_and_tips'] : ''); ?></textarea>
                                </div>
                                <div class="inline-edit-actions">
                                    <button type="button" class="inline-edit-save">Save Changes</button>
                                    <button type="button" class="inline-edit-cancel">Cancel</button>
                                </div>
                                <div class="inline-edit-message" aria-live="polite"></div>
                            </div>
                        <?php endif; ?>
                        <?php if (!$is_shared_snapshot): ?>
                            <button class="resource-report-btn" onclick="openReportModal('<?php echo esc_js($item['resource_name']); ?>', <?php echo esc_attr((string) $render_index); ?>)">
                                Report an Issue
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
<?php endforeach;

        return ob_get_clean();
    }

    /**
     * AJAX resource filtering endpoint.
     *
     * @return void
     */
    public function filter_resources_ajax()
    {
        check_ajax_referer('monday_resources_nonce', 'nonce');

        $service_area = array();
        if (isset($_POST['service_area'])) {
            $raw_service_area = wp_unslash($_POST['service_area']);
            $service_area = is_array($raw_service_area) ? $raw_service_area : array($raw_service_area);
            $service_area = array_values(array_filter(array_map('sanitize_text_field', $service_area)));
        }
        $provider_type = isset($_POST['provider_type']) ? sanitize_text_field(wp_unslash($_POST['provider_type'])) : '';
        $q = isset($_POST['q']) ? sanitize_text_field(wp_unslash($_POST['q'])) : '';

        $services_offered = array();
        if (isset($_POST['services_offered'])) {
            $raw_services = wp_unslash($_POST['services_offered']);
            $services_offered = is_array($raw_services) ? $raw_services : array($raw_services);
            $services_offered = array_values(array_filter(array_map('sanitize_text_field', $services_offered)));
        }

        $population = array();
        if (isset($_POST['population'])) {
            $raw_population = wp_unslash($_POST['population']);
            $population = is_array($raw_population) ? $raw_population : array($raw_population);
            $population = array_values(array_filter(array_map('sanitize_text_field', $population)));
        }

        $page = isset($_POST['page']) ? max(1, (int) $_POST['page']) : 1;
        $per_page = isset($_POST['per_page']) ? max(1, min(100, (int) $_POST['per_page'])) : self::DEFAULT_PER_PAGE;
        $source_url = isset($_POST['source_url']) ? esc_url_raw(wp_unslash($_POST['source_url'])) : '';

        $filters = array(
            'service_area' => $service_area,
            'services_offered' => $services_offered,
            'provider_type' => $provider_type,
            'population' => $population,
            'q' => $q,
            'page' => $page,
            'per_page' => $per_page
        );

        if (isset($_POST['geography_prefilter'])) {
            $raw_geo = wp_unslash($_POST['geography_prefilter']);
            $geo_prefilters = is_array($raw_geo) ? $raw_geo : array($raw_geo);
            $geo_prefilters = array_values(array_filter(array_map('sanitize_text_field', $geo_prefilters)));
            if (!empty($geo_prefilters)) {
                $filters['geography'] = $geo_prefilters;
            }
        }

        if (isset($_POST['service_type_prefilter'])) {
            $raw_service_type = wp_unslash($_POST['service_type_prefilter']);
            $service_type_prefilters = is_array($raw_service_type) ? $raw_service_type : array($raw_service_type);
            $service_type_prefilters = array_values(array_filter(array_map('sanitize_text_field', $service_type_prefilters)));
            if (!empty($service_type_prefilters)) {
                $filters['service_type'] = $service_type_prefilters;
            }
        }

        $result = Resources_Manager::get_resources_paginated($filters);
        $items = isset($result['items']) ? $result['items'] : array();
        $total_count = isset($result['total_count']) ? (int) $result['total_count'] : 0;
        $visible_count = min($page * $per_page, $total_count);
        $has_more = $visible_count < $total_count;
        $render_offset = ($page - 1) * $per_page;
        $allow_inline_edit = self::current_user_can_inline_edit();

        if (class_exists('Resource_Analytics') && function_exists('monday_resources_is_analytics_capture_enabled') && monday_resources_is_analytics_capture_enabled()) {
            Resource_Analytics::track_search_request(array(
                'q' => $q,
                'service_area' => $service_area,
                'services_offered' => $services_offered,
                'provider_type' => $provider_type,
                'population' => $population,
                'geography_prefilter' => isset($filters['geography']) ? (array) $filters['geography'] : array(),
                'service_type_prefilter' => isset($filters['service_type']) ? (array) $filters['service_type'] : array(),
                'page' => $page,
                'per_page' => $per_page,
                'result_count' => $total_count,
                'source_url' => $source_url
            ));
        }

        wp_send_json_success(array(
            'html' => self::render_resources_grid_html($items, $render_offset, array('allow_inline_edit' => $allow_inline_edit)),
            'page' => $page,
            'per_page' => $per_page,
            'visible_count' => $visible_count,
            'total_count' => $total_count,
            'has_more' => $has_more,
            'facets' => Resources_Manager::get_resource_filter_facets($filters)
        ));
    }

    /**
     * Build backward-compatible shortcode prefilters.
     *
     * @param array $atts
     * @return array
     */
    private function build_prefilters_from_shortcode($atts)
    {
        $filters = array();

        if (!empty($atts['geography'])) {
            $geographies = array_map('trim', explode(',', $atts['geography']));
            $geographies = array_values(array_filter($geographies));
            if (!empty($geographies)) {
                $filters['geography'] = $geographies;
            }
        }

        if (!empty($atts['service_type'])) {
            $service_types = array_map('trim', explode(',', $atts['service_type']));
            $service_types = array_values(array_filter($service_types));
            if (!empty($service_types)) {
                $filters['service_type'] = $service_types;
            }
        }

        return $filters;
    }

    /**
     * Check whether current user can use inline edit controls.
     *
     * @return bool
     */
    private static function current_user_can_inline_edit()
    {
        $manage_cap = function_exists('monday_resources_get_manage_capability')
            ? monday_resources_get_manage_capability()
            : 'manage_options';

        return current_user_can($manage_cap) || current_user_can('manage_options');
    }

    /**
     * Always-visible fields in card body.
     *
     * @return array
     */
    private static function get_always_visible_fields()
    {
        return array(
            'service_area' => 'Service Areas',
            'phone' => 'Phone',
            'target_population' => 'Target Population'
        );
    }

    /**
     * Hidden detail sections in card body.
     *
     * @return array
     */
    private static function get_hidden_details_fields()
    {
        return array(
            'contact_info' => array(
                'label' => 'Contact Information',
                'fields' => array(
                    'alternate_phone' => 'Alternate Phone',
                    'email' => 'Email',
                    'website' => 'Website'
                )
            ),
            'location_hours' => array(
                'label' => 'Location & Hours',
                'fields' => array(
                    'physical_address' => 'Physical Address',
                    'counties_served' => 'Counties Served',
                    'hours_of_operation' => 'Hours of Operation'
                )
            ),
            'eligibility' => array(
                'label' => 'Eligibility Requirements',
                'fields' => array(
                    'income_requirements' => 'Income Requirements',
                    'residency_requirements' => 'Residency Requirements',
                    'other_eligibility' => 'Other Eligibility Requirements',
                    'eligibility_notes' => 'Eligibility Notes'
                )
            ),
            'how_to_apply' => array(
                'label' => 'How to Apply',
                'fields' => array(
                    'how_to_apply' => 'Application Process',
                    'documents_required' => 'Documents Required',
                    'wait_time' => 'Typical Wait Time'
                )
            ),
            'additional_info' => array(
                'label' => 'Additional Information',
                'fields' => array(
                    'organization' => 'Organization/Agency',
                    'service_area_full' => 'Service Areas',
                    'services_offered' => 'Services Offered',
                    'provider_type' => 'Provider Type',
                    'what_they_provide' => 'What They Provide',
                    'notes_and_tips' => 'Notes & Tips'
                )
            )
        );
    }

    /**
     * Remove outbound links from already-formatted HTML while preserving text.
     *
     * @param string $html
     * @return string
     */
    private static function strip_links($html)
    {
        $html = (string) $html;
        if ($html === '') {
            return '';
        }

        $stripped = preg_replace('/<a\b[^>]*>(.*?)<\/a>/is', '$1', $html);
        return is_string($stripped) ? $stripped : $html;
    }

    /**
     * Build field classes for card styling without changing generated content.
     *
     * @param string $field_name
     * @return string
     */
    private static function get_resource_field_classes($field_name)
    {
        $slug = sanitize_html_class(str_replace('_', '-', (string) $field_name));
        $classes = array('resource-field');

        if ($slug !== '') {
            $classes[] = 'resource-field-' . $slug;
            $classes[] = 'resource-' . $slug;
        }

        if ($field_name === 'physical_address') {
            $classes[] = 'resource-address';
        }

        return implode(' ', array_unique($classes));
    }

    /**
     * Get transformed field value for card display.
     *
     * @param array $item
     * @param string $field_name
     * @return string
     */
    private static function get_field_value_for_display($item, $field_name)
    {
        switch ($field_name) {
            case 'service_area':
                $labels = self::get_service_area_labels_for_display($item);
                return self::summarize_labels($labels, 3);
            case 'service_area_full':
                $labels = self::get_service_area_labels_for_display($item);
                return implode(', ', $labels);
            case 'services_offered':
                $labels = self::get_services_offered_labels_for_display($item);
                return implode(', ', $labels);
            case 'provider_type':
                return Resource_Taxonomy::get_provider_type_label(isset($item['provider_type']) ? $item['provider_type'] : '');
            default:
                return isset($item[$field_name]) ? trim((string) $item[$field_name]) : '';
        }
    }

    /**
     * Resolve Service Area labels for card display (new schema first, legacy fallback).
     *
     * @param array $item
     * @return string[]
     */
    private static function get_service_area_labels_for_display($item)
    {
        $labels = Resource_Taxonomy::get_service_area_labels_from_pipe(isset($item['service_area']) ? $item['service_area'] : '');
        if (!empty($labels)) {
            return $labels;
        }

        $legacy = isset($item['primary_service_type']) ? trim((string) $item['primary_service_type']) : '';
        if ($legacy === '') {
            return array();
        }

        return self::map_legacy_taxonomy_labels($legacy, Resource_Taxonomy::get_service_area_terms());
    }

    /**
     * Resolve Services Offered labels for card display (new schema first, legacy fallback).
     *
     * @param array $item
     * @return string[]
     */
    private static function get_services_offered_labels_for_display($item)
    {
        $labels = Resource_Taxonomy::get_services_offered_labels_from_pipe(isset($item['services_offered']) ? $item['services_offered'] : '');
        if (!empty($labels)) {
            return $labels;
        }

        $legacy = isset($item['secondary_service_type']) ? trim((string) $item['secondary_service_type']) : '';
        if ($legacy === '') {
            return array();
        }

        return self::map_legacy_taxonomy_labels($legacy, Resource_Taxonomy::get_services_offered_terms());
    }

    /**
     * Map legacy comma/semicolon/pipe values to canonical labels with readable fallback.
     *
     * @param string $value
     * @param array $term_map
     * @return string[]
     */
    private static function map_legacy_taxonomy_labels($value, $term_map)
    {
        $value = trim((string) $value);
        if ($value === '') {
            return array();
        }

        $tokens = Resource_Taxonomy::parse_pipe_slugs($value);
        if (count($tokens) === 1) {
            $parts = preg_split('/\s*,\s*|\s*;\s*/', $value);
            if (is_array($parts) && !empty($parts)) {
                $tokens = $parts;
            }
        }

        $labels = array();
        foreach ((array) $tokens as $token) {
            $token = trim((string) $token);
            if ($token === '') {
                continue;
            }

            $slug = Resource_Taxonomy::normalize_slug($token);
            if (isset($term_map[$slug])) {
                $labels[$term_map[$slug]] = $term_map[$slug];
                continue;
            }

            $labels[self::humanize_label_token($token)] = self::humanize_label_token($token);
        }

        return array_values($labels);
    }

    /**
     * Convert unknown slug-like token to readable label.
     *
     * @param string $token
     * @return string
     */
    private static function humanize_label_token($token)
    {
        $token = trim((string) $token);
        if ($token === '') {
            return '';
        }

        $is_slug_like = preg_match('/[-_]/', $token) === 1;
        $clean = preg_replace('/\s+/', ' ', str_replace(array('-', '_'), ' ', $token));
        $clean = is_string($clean) ? trim($clean) : $token;

        if ($is_slug_like || strtolower($clean) === $clean) {
            return ucwords($clean);
        }

        return $clean;
    }

    /**
     * Summarize labels as "a, b, c +N more".
     *
     * @param array $labels
     * @param int $max_visible
     * @return string
     */
    private static function summarize_labels($labels, $max_visible = 3)
    {
        if (!is_array($labels) || empty($labels)) {
            return '';
        }

        $max_visible = max(1, (int) $max_visible);
        if (count($labels) <= $max_visible) {
            return implode(', ', $labels);
        }

        $visible = array_slice($labels, 0, $max_visible);
        $remaining = count($labels) - $max_visible;
        return implode(', ', $visible) . ' +' . $remaining . ' more';
    }
}
