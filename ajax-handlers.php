<?php
/**
 * AJAX Handlers for Shopify WooCommerce Importer
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

// Save configuration AJAX handler
add_action('wp_ajax_shopify_save_config', function() {
    check_ajax_referer('shopify_import', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_die('Unauthorized');
    }
    
    $shop_url = sanitize_text_field($_POST['shop_url']);
    $api_token = sanitize_text_field($_POST['api_token']);
    $client_id = sanitize_text_field($_POST['client_id']);
    $client_secret = sanitize_text_field($_POST['client_secret']);
    
    update_option('shopify_shop_url', $shop_url);
    update_option('shopify_api_token', $api_token);
    update_option('shopify_client_id', $client_id);
    update_option('shopify_client_secret', $client_secret);
    
    wp_send_json_success(['message' => 'Configuration saved successfully']);
});

// Test API connection
add_action('wp_ajax_shopify_test_connection', function() {
    check_ajax_referer('shopify_import', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_die('Unauthorized');
    }
    
    $shop_url = sanitize_text_field($_POST['shop_url']);
    $api_token = sanitize_text_field($_POST['api_token']);
    $client_id = sanitize_text_field($_POST['client_id']);
    $client_secret = sanitize_text_field($_POST['client_secret']);
    
    $url = "https://$shop_url/admin/api/2025-07/shop.json";
    
    // For Shopify, we need to use Basic Auth with client credentials
    if (!empty($client_id) && !empty($client_secret)) {
        // Use Basic Authentication with client credentials
        $args = [
            'headers' => [
                'Authorization' => 'Basic ' . base64_encode($client_id . ':' . $client_secret),
                'Content-Type' => 'application/json'
            ],
            'timeout' => 10
        ];
    } else if (!empty($api_token)) {
        // Use X-Shopify-Access-Token for direct API tokens
        $args = [
            'headers' => [
                'X-Shopify-Access-Token' => $api_token,
                'Content-Type' => 'application/json'
            ],
            'timeout' => 10
        ];
    } else {
        wp_send_json_error(['message' => 'No authentication credentials provided']);
        return;
    }
    
    $response = wp_remote_get($url, $args);
    
    if (is_wp_error($response)) {
        wp_send_json_error(['message' => 'Connection failed: ' . $response->get_error_message()]);
    }
    
    $status_code = wp_remote_retrieve_response_code($response);
    if ($status_code !== 200) {
        wp_send_json_error(['message' => "API returned status code: $status_code"]);
    }
    
    $body = wp_remote_retrieve_body($response);
    $data = json_decode($body, true);
    
    if (isset($data['shop'])) {
        wp_send_json_success([
            'message' => 'Connection successful!',
            'shop_name' => $data['shop']['name'],
            'shop_domain' => $data['shop']['domain']
        ]);
    } else {
        wp_send_json_error(['message' => 'Invalid response from Shopify API']);
    }
});
