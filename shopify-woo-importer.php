<?php
/**
 * Plugin Name: Advanced Shopify to WooCommerce Importer
 * Description: Εισάγει προϊόντα, κατηγορίες και όλα τα δεδομένα από Shopify στο WooCommerce μέσω Shopify Admin API.
 * Version: 1.0
 * Author: Your Name
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

class ShopifyWooImporter {
    
    private $shop_url;
    private $api_token;
    private $log_messages = [];
    
    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('wp_ajax_shopify_import_collections', [$this, 'ajax_import_collections']);
        add_action('wp_ajax_shopify_import_products', [$this, 'ajax_import_products']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);
    }
    
    public function add_admin_menu() {
        add_menu_page(
            'Shopify Import', 
            'Shopify Import', 
            'manage_options', 
            'shopify-import', 
            [$this, 'admin_page'],
            'dashicons-download'
        );
    }
    
    public function enqueue_scripts($hook) {
        if ($hook !== 'toplevel_page_shopify-import') {
            return;
        }
        wp_enqueue_script('jquery');
    }
    
    public function admin_page() {
        ?>
        <div class="wrap">
            <h1>Shopify to WooCommerce Importer</h1>
            
            <form id="shopify-config" method="post">
                <table class="form-table">
                    <tr>
                        <th scope="row">Shop URL</th>
                        <td>
                            <input type="text" name="shop_url" id="shop_url" 
                                   value="<?php echo esc_attr(get_option('shopify_shop_url', 'teleiakaixantra.myshopify.com')); ?>" 
                                   placeholder="yourshop.myshopify.com" class="regular-text" />
                            <p class="description">Το Shopify store URL σας (π.χ. yourshop.myshopify.com)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Admin API Access Token</th>
                        <td>
                            <input type="password" name="api_token" id="api_token" 
                                   value="<?php echo esc_attr(get_option('shopify_api_token', '')); ?>" 
                                   placeholder="shpat_..." class="regular-text" />
                            <p class="description">Από Shopify Admin > Settings > Apps > Develop apps > [Your App] > API credentials</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Client ID</th>
                        <td>
                            <input type="text" name="client_id" id="client_id" 
                                   value="<?php echo esc_attr(get_option('shopify_client_id', '')); ?>" 
                                   placeholder="Client ID από το app" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Client Secret</th>
                        <td>
                            <input type="password" name="client_secret" id="client_secret" 
                                   value="<?php echo esc_attr(get_option('shopify_client_secret', '')); ?>" 
                                   placeholder="Client Secret από το app" class="regular-text" />
                            <p class="description">Χρησιμοποιήστε Client ID & Secret για Bearer token authentication</p>
                        </td>
                    </tr>
                </table>
                
                <p class="submit">
                    <input type="submit" name="save_config" class="button button-secondary" value="Save Configuration" />
                    <button type="button" id="test-connection" class="button">Test Connection</button>
                </p>
            </form>
            
            <hr>
            
            <h2>Import Actions</h2>
            <p>
                <button type="button" id="import-collections" class="button button-primary">1. Import Collections (Categories)</button>
                <button type="button" id="import-products" class="button button-primary">2. Import Products</button>
            </p>
            
            <div id="import-progress" style="display: none;">
                <h3>Import Progress</h3>
                <div id="progress-bar" style="width: 100%; background-color: #f0f0f0; border-radius: 3px;">
                    <div id="progress-fill" style="width: 0%; height: 20px; background-color: #0073aa; border-radius: 3px; transition: width 0.3s;"></div>
                </div>
                <p id="progress-text">Starting import...</p>
            </div>
            
            <div id="import-log" style="display: none;">
                <h3>Import Log</h3>
                <textarea id="log-content" style="width: 100%; height: 300px;" readonly></textarea>
            </div>
        </div>
        
        <script>
        jQuery(document).ready(function($) {
            // Save configuration
            $('#shopify-config').on('submit', function(e) {
                e.preventDefault();
                $.post(ajaxurl, {
                    action: 'shopify_save_config',
                    shop_url: $('#shop_url').val(),
                    api_token: $('#api_token').val(),
                    client_id: $('#client_id').val(),
                    client_secret: $('#client_secret').val(),
                    nonce: '<?php echo wp_create_nonce('shopify_import'); ?>'
                }, function(response) {
                    alert('Configuration saved!');
                });
            });
            
            // Import collections
            $('#import-collections').on('click', function() {
                startImport('collections');
            });
            
            // Import products
            $('#import-products').on('click', function() {
                startImport('products');
            });
            
            // Test connection
            $('#test-connection').on('click', function() {
                var button = $(this);
                button.prop('disabled', true).text('Testing...');
                
                $.post(ajaxurl, {
                    action: 'shopify_test_connection',
                    shop_url: $('#shop_url').val(),
                    api_token: $('#api_token').val(),
                    client_id: $('#client_id').val(),
                    client_secret: $('#client_secret').val(),
                    nonce: '<?php echo wp_create_nonce('shopify_import'); ?>'
                }, function(response) {
                    if (response.success) {
                        alert('Connection successful!\nShop: ' + response.data.shop_name + '\nDomain: ' + response.data.shop_domain);
                    } else {
                        alert('Connection failed: ' + response.data.message);
                    }
                }).fail(function() {
                    alert('Connection test failed due to network error');
                }).always(function() {
                    button.prop('disabled', false).text('Test Connection');
                });
            });
            
            function startImport(type) {
                $('#import-progress').show();
                $('#import-log').show();
                $('#progress-fill').css('width', '0%');
                $('#progress-text').text('Starting ' + type + ' import...');
                $('#log-content').val('');
                
                $.ajax({
                    url: ajaxurl,
                    type: 'POST',
                    timeout: 300000, // 5 minutes timeout
                    data: {
                        action: 'shopify_import_' + type,
                        shop_url: $('#shop_url').val(),
                        api_token: $('#api_token').val(),
                        client_id: $('#client_id').val(),
                        client_secret: $('#client_secret').val(),
                        nonce: '<?php echo wp_create_nonce('shopify_import'); ?>'
                    },
                    success: function(response) {
                    if (response.success) {
                        $('#progress-fill').css('width', '100%');
                        $('#progress-text').text('Import completed successfully!');
                        $('#log-content').val(response.data.log);
                    } else {
                        $('#progress-text').text('Import failed: ' + response.data.message);
                        $('#log-content').val(response.data.log || 'No log available');
                    }
                    },
                    error: function(xhr, status, error) {
                        if (status === 'timeout') {
                            $('#progress-text').text('Import timed out - this may be normal for large catalogs');
                        } else {
                            $('#progress-text').text('Import failed: ' + error);
                        }
                        $('#log-content').val('Network error: ' + status + ' - ' + error);
                    }
                });
            }
        });
        </script>
        <?php
        
        // Handle configuration save
        if (isset($_POST['save_config'])) {
            update_option('shopify_shop_url', sanitize_text_field($_POST['shop_url']));
            update_option('shopify_api_token', sanitize_text_field($_POST['api_token']));
            echo '<div class="updated"><p>Configuration saved!</p></div>';
        }
    }
    
    public function ajax_import_collections() {
        check_ajax_referer('shopify_import', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        $this->shop_url = sanitize_text_field($_POST['shop_url']);
        $this->api_token = sanitize_text_field($_POST['api_token']) ?: sanitize_text_field($_POST['private_token']);
        
        try {
            $count = $this->import_collections();
            wp_send_json_success([
                'message' => "Imported $count collections successfully!",
                'log' => implode("\n", $this->log_messages)
            ]);
        } catch (Exception $e) {
            wp_send_json_error([
                'message' => $e->getMessage(),
                'log' => implode("\n", $this->log_messages)
            ]);
        }
    }
    
    public function ajax_import_products() {
        check_ajax_referer('shopify_import', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        
        // Increase time limit for import
        set_time_limit(300); // 5 minutes
        ini_set('memory_limit', '512M');
        
        $this->shop_url = sanitize_text_field($_POST['shop_url']);
        $this->api_token = sanitize_text_field($_POST['api_token']) ?: sanitize_text_field($_POST['private_token']);
        
        try {
            $count = $this->import_products();
            wp_send_json_success([
                'message' => "Imported $count products successfully!",
                'log' => implode("\n", $this->log_messages)
            ]);
        } catch (Exception $e) {
            wp_send_json_error([
                'message' => $e->getMessage(),
                'log' => implode("\n", $this->log_messages)
            ]);
        }
    }
    
    private function log($message) {
        $this->log_messages[] = date('Y-m-d H:i:s') . ' - ' . $message;
        error_log('Shopify Import: ' . $message);
    }
    
    private function get_access_token() {
        // If we have a direct API token, use it
        if (!empty($this->api_token)) {
            return $this->api_token;
        }
        
        // If we have client credentials, generate bearer token
        $client_id = get_option('shopify_client_id', '');
        $client_secret = get_option('shopify_client_secret', '');
        
        if (!empty($client_id) && !empty($client_secret)) {
            return base64_encode($client_id . ':' . $client_secret);
        }
        
        throw new Exception('No valid authentication credentials found');
    }
    
    private function make_api_request($endpoint) {
        $url = "https://{$this->shop_url}/admin/api/2025-07/{$endpoint}";
        
        $access_token = $this->get_access_token();
        $client_id = get_option('shopify_client_id', '');
        
        // Use Basic Auth if we have client credentials
        if (!empty($client_id)) {
            $args = [
                'headers' => [
                    'Authorization' => 'Basic ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'timeout' => 30
            ];
        } else {
            // Use X-Shopify-Access-Token for direct API tokens
            $args = [
                'headers' => [
                    'X-Shopify-Access-Token' => $access_token,
                    'Content-Type' => 'application/json'
                ],
                'timeout' => 30
            ];
        }
        
        $response = wp_remote_get($url, $args);
        
        if (is_wp_error($response)) {
            throw new Exception('API Request failed: ' . $response->get_error_message());
        }
        
        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $response_body = wp_remote_retrieve_body($response);
            $this->log("API Error - Status: $status_code, URL: $url, Response: $response_body");
            throw new Exception("API returned status code: $status_code for endpoint: $endpoint");
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid JSON response from API');
        }
        
        return $data;
    }
    
    private function import_collections() {
        $this->log('Starting collections import...');
        
        // Alternative approach: Get categories from products
        try {
            $this->log('Trying to get collections from products...');
            $data = $this->make_api_request("products.json?limit=50&fields=product_type");
            $products = $data['products'] ?? [];
            
            $categories = [];
            foreach ($products as $product) {
                if (!empty($product['product_type'])) {
                    $categories[$product['product_type']] = $product['product_type'];
                }
            }
            
            $total_imported = 0;
            foreach ($categories as $category_name) {
                $category_id = $this->get_or_create_category($category_name);
                if ($category_id) {
                    $total_imported++;
                    $this->log("Created category: $category_name (ID: $category_id)");
                }
            }
            
            $this->log("Collections import completed. Total imported: $total_imported");
            return $total_imported;
            
        } catch (Exception $e) {
            $this->log('Failed to import collections from products: ' . $e->getMessage());
            
            // Fallback: Try direct collection endpoints
            $page = 1;
            $limit = 250;
            $total_imported = 0;
            
            do {
                try {
                    $data = $this->make_api_request("custom_collections.json?limit=$limit&page=$page");
                    $collections = $data['custom_collections'] ?? [];
                } catch (Exception $e) {
                    try {
                        $data = $this->make_api_request("smart_collections.json?limit=$limit&page=$page");
                        $collections = $data['smart_collections'] ?? [];
                    } catch (Exception $e2) {
                        $this->log('All collection endpoints failed. Skipping collections import.');
                        return 0;
                    }
                }
                
                $this->log("Processing page $page with " . count($collections) . " collections");
                
                foreach ($collections as $collection) {
                    $this->import_single_collection($collection);
                    $total_imported++;
                }
                
                $page++;
            } while (count($collections) === $limit);
            
            $this->log("Collections import completed. Total imported: $total_imported");
            return $total_imported;
        }
    }
    
    private function import_single_collection($collection) {
        $term_name = $collection['title'];
        $term_slug = sanitize_title($collection['handle']);
        
        // Check if category already exists
        $existing_term = get_term_by('slug', $term_slug, 'product_cat');
        
        if ($existing_term) {
            $this->log("Category '$term_name' already exists, skipping");
            return $existing_term->term_id;
        }
        
        $term_data = wp_insert_term(
            $term_name,
            'product_cat',
            [
                'slug' => $term_slug,
                'description' => wp_strip_all_tags($collection['body_html'] ?? '')
            ]
        );
        
        if (is_wp_error($term_data)) {
            $this->log("Failed to create category '$term_name': " . $term_data->get_error_message());
            return false;
        }
        
        $term_id = $term_data['term_id'];
        
        // Save Shopify ID for reference
        update_term_meta($term_id, 'shopify_collection_id', $collection['id']);
        
        // Handle collection image if exists
        if (!empty($collection['image']['src'])) {
            $this->set_category_image($term_id, $collection['image']['src']);
        }
        
        $this->log("Created category: $term_name (ID: $term_id)");
        return $term_id;
    }
    
    private function set_category_image($term_id, $image_url) {
        try {
            $image_id = $this->download_image($image_url, "category-$term_id");
            if ($image_id) {
                update_term_meta($term_id, 'thumbnail_id', $image_id);
                $this->log("Set category image for term ID: $term_id");
            }
        } catch (Exception $e) {
            $this->log("Failed to set category image: " . $e->getMessage());
        }
    }
    
    private function import_products() {
        $this->log('Starting products import...');
        
        $limit = 10; // Very small limit to avoid timeouts
        $total_imported = 0;
        $page_info = null;
        
        do {
            // Build URL with cursor-based pagination
            $url = "products.json?limit=$limit";
            if ($page_info) {
                $url .= "&page_info=" . urlencode($page_info);
            }
            
            $response = $this->make_api_request_with_headers($url);
            $data = $response['data'];
            $headers = $response['headers'];
            $products = $data['products'] ?? [];
            
            $this->log("Processing batch with " . count($products) . " products");
            
            foreach ($products as $product) {
                try {
                    $this->import_single_product($product);
                    $total_imported++;
                    $this->log("Imported product: " . $product['title']);
                } catch (Exception $e) {
                    $this->log("Failed to import product '" . $product['title'] . "': " . $e->getMessage());
                    // Continue with next product instead of failing completely
                }
            }
            
            // Get next page info from Link header
            $page_info = $this->extract_next_page_info($headers);
            
        } while (!empty($products) && $page_info);
        
        $this->log("Products import completed. Total imported: $total_imported");
        return $total_imported;
    }
    
    private function make_api_request_with_headers($endpoint) {
        $url = "https://{$this->shop_url}/admin/api/2025-07/{$endpoint}";
        
        $access_token = $this->get_access_token();
        $client_id = get_option('shopify_client_id', '');
        
        // Use Basic Auth if we have client credentials
        if (!empty($client_id)) {
            $args = [
                'headers' => [
                    'Authorization' => 'Basic ' . $access_token,
                    'Content-Type' => 'application/json'
                ],
                'timeout' => 30
            ];
        } else {
            // Use X-Shopify-Access-Token for direct API tokens
            $args = [
                'headers' => [
                    'X-Shopify-Access-Token' => $access_token,
                    'Content-Type' => 'application/json'
                ],
                'timeout' => 30
            ];
        }
        
        $response = wp_remote_get($url, $args);
        
        if (is_wp_error($response)) {
            throw new Exception('API Request failed: ' . $response->get_error_message());
        }
        
        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            $response_body = wp_remote_retrieve_body($response);
            $this->log("API Error - Status: $status_code, URL: $url, Response: $response_body");
            throw new Exception("API returned status code: $status_code for endpoint: $endpoint");
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid JSON response from API');
        }
        
        return [
            'data' => $data,
            'headers' => wp_remote_retrieve_headers($response)
        ];
    }
    
    private function extract_next_page_info($headers) {
        $link_header = $headers['link'] ?? '';
        if (empty($link_header)) {
            return null;
        }
        
        // Parse Link header for next page info
        if (preg_match('/<[^>]*[?&]page_info=([^&>]+)[^>]*>;\s*rel="next"/', $link_header, $matches)) {
            return urldecode($matches[1]);
        }
        
        return null;
    }
    
    private function import_single_product($product) {
        $product_title = $product['title'];
        
        // Check if product already exists
        $existing_product = $this->get_product_by_shopify_id($product['id']);
        if ($existing_product) {
            $this->log("Product '$product_title' already exists, skipping");
            return;
        }
        
        // Determine product type based on variants
        $variants = $product['variants'] ?? [];
        $has_multiple_variants = count($variants) > 1;
        
        if ($has_multiple_variants) {
            $wc_product = new WC_Product_Variable();
        } else {
            $wc_product = new WC_Product_Simple();
        }
        
        // Set basic product data
        $wc_product->set_name($product_title);
        $wc_product->set_description($product['body_html'] ?? '');
        $wc_product->set_short_description($this->generate_short_description($product['body_html'] ?? ''));
        $wc_product->set_status('publish');
        $wc_product->set_catalog_visibility('visible');
        
        // Set SEO data
        if (!empty($product['handle'])) {
            $wc_product->set_slug($product['handle']);
        }
        
        // Save product to get ID
        $product_id = $wc_product->save();
        
        // Save Shopify ID for reference
        update_post_meta($product_id, 'shopify_product_id', $product['id']);
        
        // Handle product images
        $this->set_product_images($product_id, $product['images'] ?? []);
        
        // Handle categories
        $this->set_product_categories($product_id, $product);
        
        // Handle variants
        if ($has_multiple_variants) {
            $this->create_product_variations($product_id, $variants, $product);
        } else {
            // Simple product - set price from first variant
            $variant = $variants[0] ?? [];
            if (!empty($variant['price'])) {
                $wc_product->set_regular_price($variant['price']);
                if (!empty($variant['compare_at_price']) && $variant['compare_at_price'] > $variant['price']) {
                    $wc_product->set_sale_price($variant['price']);
                    $wc_product->set_regular_price($variant['compare_at_price']);
                }
            }
            
            // Set stock
            if (isset($variant['inventory_quantity'])) {
                $wc_product->set_manage_stock(true);
                $wc_product->set_stock_quantity($variant['inventory_quantity']);
            }
            
            // Set SKU
            if (!empty($variant['sku'])) {
                $wc_product->set_sku($variant['sku']);
            }
            
            $wc_product->save();
        }
        
        $this->log("Imported product: $product_title (ID: $product_id)");
    }
    
    private function get_product_by_shopify_id($shopify_id) {
        $posts = get_posts([
            'post_type' => 'product',
            'meta_key' => 'shopify_product_id',
            'meta_value' => $shopify_id,
            'posts_per_page' => 1
        ]);
        
        return !empty($posts) ? $posts[0] : false;
    }
    
    private function generate_short_description($html) {
        $text = wp_strip_all_tags($html);
        return wp_trim_words($text, 30);
    }
    
    private function set_product_images($product_id, $images) {
        if (empty($images)) {
            return;
        }
        
        $image_ids = [];
        
        foreach ($images as $index => $image) {
            try {
                $image_id = $this->download_image($image['src'], "product-$product_id-$index");
                if ($image_id) {
                    $image_ids[] = $image_id;
                }
            } catch (Exception $e) {
                $this->log("Failed to download image: " . $e->getMessage());
            }
        }
        
        if (!empty($image_ids)) {
            // Set first image as featured image
            set_post_thumbnail($product_id, $image_ids[0]);
            
            // Set gallery images
            if (count($image_ids) > 1) {
                update_post_meta($product_id, '_product_image_gallery', implode(',', array_slice($image_ids, 1)));
            }
        }
    }
    
    private function download_image($url, $filename_prefix) {
        require_once(ABSPATH . 'wp-admin/includes/media.php');
        require_once(ABSPATH . 'wp-admin/includes/file.php');
        require_once(ABSPATH . 'wp-admin/includes/image.php');
        
        $image_id = media_sideload_image($url, 0, null, 'id');
        
        if (is_wp_error($image_id)) {
            throw new Exception('Failed to download image: ' . $image_id->get_error_message());
        }
        
        return $image_id;
    }
    
    private function set_product_categories($product_id, $product) {
        $category_ids = [];
        
        // Map Shopify product type to WooCommerce category
        if (!empty($product['product_type'])) {
            $category_id = $this->get_or_create_category($product['product_type']);
            if ($category_id) {
                $category_ids[] = $category_id;
            }
        }
        
        // You can extend this to map collections to categories
        // This would require additional API calls to get product collections
        
        if (!empty($category_ids)) {
            wp_set_object_terms($product_id, $category_ids, 'product_cat');
        }
    }
    
    private function get_or_create_category($category_name) {
        $term = get_term_by('name', $category_name, 'product_cat');
        
        if ($term) {
            return $term->term_id;
        }
        
        $term_data = wp_insert_term($category_name, 'product_cat');
        
        if (is_wp_error($term_data)) {
            return false;
        }
        
        return $term_data['term_id'];
    }
    
    private function create_product_variations($product_id, $variants, $product) {
        // This is a complex function that would handle variable products
        // For now, we'll create simple products for each variant
        $this->log("Variable products not fully implemented yet - creating simple product with first variant");
        
        $first_variant = $variants[0] ?? [];
        $wc_product = wc_get_product($product_id);
        
        if (!empty($first_variant['price'])) {
            $wc_product->set_regular_price($first_variant['price']);
        }
        
        if (!empty($first_variant['sku'])) {
            $wc_product->set_sku($first_variant['sku']);
        }
        
        $wc_product->save();
    }
}

// Include AJAX handlers
require_once plugin_dir_path(__FILE__) . 'ajax-handlers.php';

// Initialize the plugin
new ShopifyWooImporter();
