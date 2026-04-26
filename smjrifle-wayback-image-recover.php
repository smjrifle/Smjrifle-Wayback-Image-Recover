<?php
/**
 * Plugin Name: Smjrifle Wayback Image Recover
 * Description: Recovers missing images from Wayback Machine and regenerates thumbnails.
 * Version: 1.0.0
 * Author: Smjrifle
 * Text Domain: smjrifle-wayback-image-recover
 * Domain Path: /languages
 * License: GPL2
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) exit;

class Smjrifle_Wayback_Image_Recover {

    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        
        // AJAX handlers
        add_action('wp_ajax_swir_fetch_cdx', [$this, 'ajax_fetch_cdx']);
        add_action('wp_ajax_swir_fetch_media_library', [$this, 'ajax_fetch_media_library']);
        add_action('wp_ajax_swir_recover_image', [$this, 'ajax_recover_image']);
        add_action('wp_ajax_swir_clear_results', [$this, 'ajax_clear_results']);
        add_action('wp_ajax_swir_fetch_single', [$this, 'ajax_fetch_single']);

        // Media Library integration
        add_filter('manage_media_columns', [$this, 'add_media_column']);
        add_action('manage_media_custom_column', [$this, 'render_media_column'], 10, 2);
        add_filter('attachment_fields_to_edit', [$this, 'add_media_edit_button'], 10, 2);
    }

    public function add_admin_menu() {
        add_management_page(
            __('Smjrifle Wayback Image Recover', 'smjrifle-wayback-image-recover'),
            __('Wayback Recover', 'smjrifle-wayback-image-recover'),
            'manage_options',
            'smjrifle-wayback-image-recover',
            [$this, 'render_admin_page']
        );
    }

    public function register_settings() {
        register_setting('swir_settings', 'swir_domain_name');
    }

    public function enqueue_assets($hook) {
        $allowed_hooks = [
            'tools_page_smjrifle-wayback-image-recover',
            'upload.php',
            'post.php'
        ];
        
        if (!in_array($hook, $allowed_hooks)) return;

        wp_enqueue_style('swir-style', plugins_url('assets/style.css', __FILE__));
        wp_enqueue_script('swir-script', plugins_url('assets/script.js', __FILE__), ['jquery'], '1.0.1', true);
        
        wp_localize_script('swir-script', 'swir_ajax', [
            'ajax_url'    => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce('swir_nonce'),
            'stats'       => get_option('swir_stats', ['total' => 0, 'recovered' => 0, 'skipped' => 0, 'failed' => 0]),
            'failed_list' => get_option('swir_failed_list', [])
        ]);
    }

    public function render_admin_page() {
        $domain = get_option('swir_domain_name', parse_url(home_url(), PHP_URL_HOST));
        ?>
        <div class="wrap swir-admin-wrap">
            <h1><?php echo esc_html__('Smjrifle Wayback Image Recover', 'smjrifle-wayback-image-recover'); ?></h1>
            <div class="swir-card">
                <form method="post" action="options.php">
                    <?php settings_fields('swir_settings'); ?>
                    <table class="form-table">
                        <tr>
                            <th scope="row"><label for="swir_domain_name"><?php echo esc_html__('Domain to Recover From', 'smjrifle-wayback-image-recover'); ?></label></th>
                            <td>
                                <input name="swir_domain_name" type="text" id="swir_domain_name" value="<?php echo esc_attr($domain); ?>" class="regular-text" placeholder="example.com">
                                <p class="description"><?php echo esc_html__('The domain used in the Wayback Machine archives (e.g., interpraxis.com).', 'smjrifle-wayback-image-recover'); ?></p>
                            </td>
                        </tr>
                    </table>
                    <?php submit_button(__('Save Settings', 'smjrifle-wayback-image-recover')); ?>
                </form>
            </div>

            <div class="swir-card swir-action-card">
                <h2><?php echo esc_html__('Start Recovery', 'smjrifle-wayback-image-recover'); ?></h2>
                <p><?php echo esc_html__('This will scan the Wayback Machine for all images in wp-content/uploads/ and download any that are missing locally.', 'smjrifle-wayback-image-recover'); ?></p>
                <div class="swir-controls">
                    <button id="swir-start-scan" class="button button-primary"><?php echo esc_html__('Scan Wayback (Full History)', 'smjrifle-wayback-image-recover'); ?></button>
                    <button id="swir-scan-library" class="button button-secondary"><?php echo esc_html__('Scan Media Library (Fix Broken)', 'smjrifle-wayback-image-recover'); ?></button>
                    <button id="swir-stop-scan" class="button" style="display:none;"><?php echo esc_html__('Stop', 'smjrifle-wayback-image-recover'); ?></button>
                    <button id="swir-clear-results" class="button"><?php echo esc_html__('Clear All Results', 'smjrifle-wayback-image-recover'); ?></button>
                </div>

                <div id="swir-progress-container" style="display:none;">
                    <div class="swir-stats">
                        <div class="swir-stat-item"><?php echo esc_html__('Total:', 'smjrifle-wayback-image-recover'); ?> <span id="swir-stat-total">0</span></div>
                        <div class="swir-stat-item"><?php echo esc_html__('Recovered:', 'smjrifle-wayback-image-recover'); ?> <span id="swir-stat-recovered">0</span></div>
                        <div class="swir-stat-item"><?php echo esc_html__('Skipped:', 'smjrifle-wayback-image-recover'); ?> <span id="swir-stat-skipped">0</span></div>
                        <div class="swir-stat-item"><?php echo esc_html__('Failed:', 'smjrifle-wayback-image-recover'); ?> <span id="swir-stat-failed">0</span></div>
                    </div>
                    <div class="swir-progress-bar">
                        <div id="swir-progress-fill" style="width: 0%;"></div>
                    </div>
                    <div id="swir-status-text"><?php echo esc_html__('Initializing...', 'smjrifle-wayback-image-recover'); ?></div>
                </div>

                <div class="swir-results-container" style="display:none;">
                    <div class="swir-tabs">
                        <button class="swir-tab active" data-tab="failed"><?php echo esc_html__('Failed', 'smjrifle-wayback-image-recover'); ?> (<span id="swir-count-failed">0</span>)</button>
                        <button class="swir-tab" data-tab="success"><?php echo esc_html__('Success', 'smjrifle-wayback-image-recover'); ?> (<span id="swir-count-success">0</span>)</button>
                    </div>
                    <div id="swir-tab-failed" class="swir-tab-content active">
                        <ul id="swir-list-failed" class="swir-result-list"></ul>
                    </div>
                    <div id="swir-tab-success" class="swir-tab-content">
                        <ul id="swir-list-success" class="swir-result-list"></ul>
                    </div>
                </div>

                <div id="swir-log" class="swir-log"></div>
            </div>
        </div>
        <?php
    }

    public function ajax_fetch_cdx() {
        check_ajax_referer('swir_nonce', 'nonce');
        
        $domain = get_option('swir_domain_name');
        if (!$domain) {
            wp_send_json_error(__('Please set a domain name in the settings.', 'smjrifle-wayback-image-recover'));
        }

        $url = "https://web.archive.org/cdx/search/xd?url=" . urlencode($domain . "/wp-content/uploads/") . "&matchType=prefix&output=json&fl=original,timestamp&collapse=urlkey";
        
        $response = wp_remote_get($url, [
            'timeout'    => 60,
            'user-agent' => 'SmjrifleWaybackRecover/1.0; ' . home_url()
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error('External API Error: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            wp_send_json_error('Wayback API returned code ' . $code);
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        
        if (empty($data) || count($data) < 2) {
            wp_send_json_error('No images found in Wayback Machine for this domain.');
        }

        // Remove header row
        array_shift($data);

        // Filter out non-images (basic check by extension)
        $images = [];
        $allowed_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];
        
        foreach ($data as $item) {
            $original_url = $item[0];
            $ext = strtolower(pathinfo(parse_url($original_url, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (in_array($ext, $allowed_exts)) {
                $images[] = [
                    'url' => $original_url,
                    'timestamp' => $item[1]
                ];
            }
        }

        $this->update_stats(null, count($images));

        wp_send_json_success($images);
    }

    public function ajax_fetch_media_library() {
        check_ajax_referer('swir_nonce', 'nonce');
        
        $args = [
            'post_type'      => 'attachment',
            'post_mime_type' => 'image',
            'post_status'    => 'inherit',
            'posts_per_page' => -1,
            'fields'         => 'ids'
        ];

        $attachment_ids = get_posts($args);
        $broken_images = [];

        foreach ($attachment_ids as $id) {
            $file = get_attached_file($id);
            if (!$file || !file_exists($file)) {
                $relative_path = str_replace(ABSPATH, '', $file);
                $domain = get_option('swir_domain_name');
                $broken_images[] = [
                    'url'           => 'http://' . $domain . '/' . ltrim($relative_path, '/'),
                    'attachment_id' => $id,
                    'is_library'    => true
                ];
            }
        }

        $this->update_stats(null, count($broken_images));
        wp_send_json_success($broken_images);
    }

    public function ajax_recover_image() {
        check_ajax_referer('swir_nonce', 'nonce');
        
        $image_url     = $_POST['image_url'];
        $timestamp     = !empty($_POST['timestamp']) ? $_POST['timestamp'] : null;
        $is_library    = !empty($_POST['is_library']);
        $attachment_id = !empty($_POST['attachment_id']) ? intval($_POST['attachment_id']) : null;

        if (empty($image_url)) {
            wp_send_json_error(__('Invalid image URL.', 'smjrifle-wayback-image-recover'));
        }

        // For library scans, we need to find the timestamp first if not provided
        if ($is_library && !$timestamp) {
            $availability_url = "http://archive.org/wayback/available?url=" . urlencode($image_url);
            $response = wp_remote_get($availability_url, ['timeout' => 30]);
            if (!is_wp_error($response)) {
                $avail_data = json_decode(wp_remote_retrieve_body($response), true);
                if (!empty($avail_data['archived_snapshots']['closest'])) {
                    $timestamp = $avail_data['archived_snapshots']['closest']['timestamp'];
                }
            }
            if (!$timestamp) {
                $this->add_to_failed($image_url, 'N/A');
                wp_send_json_error(__('No Wayback snapshot found for this library image.', 'smjrifle-wayback-image-recover'));
            }
        }

        if (!$timestamp) {
            wp_send_json_error(__('Timestamp missing.', 'smjrifle-wayback-image-recover'));
        }

        // Determine local path
        $parse = parse_url($image_url);
        $path = $parse['path'];
        $relative_path = ltrim($path, '/');
        
        $uploads_slug = 'wp-content/uploads/';
        $uploads_pos = strpos($relative_path, $uploads_slug);
        if ($uploads_pos !== false) {
            $relative_path = substr($relative_path, $uploads_pos);
        } else {
            wp_send_json_error(__('URL does not seem to be in wp-content/uploads: ', 'smjrifle-wayback-image-recover') . $image_url);
        }

        $local_full_path = ABSPATH . $relative_path;

        // Skip if exists (unless it's a library fix where we know it's missing)
        if (!$is_library && file_exists($local_full_path)) {
            $this->update_stats('skipped');
            wp_send_json_success(['status' => 'skipped', 'message' => 'Already exists: ' . basename($local_full_path)]);
        }

        // Prepare directory
        $dir = dirname($local_full_path);
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }

        $wayback_url_https = "https://web.archive.org/web/{$timestamp}id_/{$image_url}";
        $wayback_url_http  = "http://web.archive.org/web/{$timestamp}id_/{$image_url}";
        
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = null;
        $attempts = 0;
        $max_attempts = 3;

        while ($attempts < $max_attempts) {
            $current_url = ($attempts === 1) ? $wayback_url_http : $wayback_url_https;
            $tmp = download_url($current_url, 30);
            if (!is_wp_error($tmp)) break;
            $attempts++;
            if ($attempts < $max_attempts) sleep(2);
        }

        if (is_wp_error($tmp)) {
            $this->add_to_failed($image_url, $timestamp);
            wp_send_json_error(sprintf(
                __('Download failed after %1$s attempts: %2$s (%3$s)', 'smjrifle-wayback-image-recover'),
                $max_attempts, $tmp->get_error_message(), $wayback_url_https
            ));
        }

        // Move/Overwrite
        if ($attachment_id) {
            $attach_id = $attachment_id;
            @copy($tmp, $local_full_path);
        } else {
            @copy($tmp, $local_full_path);
            $filetype = wp_check_filetype(basename($local_full_path), null);
            $attachment = [
                'guid'           => home_url($relative_path), 
                'post_mime_type' => $filetype['type'],
                'post_title'     => preg_replace('/\.[^.]+$/', '', basename($local_full_path)),
                'post_content'   => '',
                'post_status'    => 'inherit'
            ];
            $attach_id = wp_insert_attachment($attachment, $local_full_path);
        }
        @unlink($tmp);

        if (is_wp_error($attach_id) || !$attach_id) {
            wp_send_json_error(__('Failed to register or update attachment.', 'smjrifle-wayback-image-recover'));
        }

        // Generate metadata (thumbnails)
        $attach_data = wp_generate_attachment_metadata($attach_id, $local_full_path);
        wp_update_attachment_metadata($attach_id, $attach_data);

        $this->update_stats('recovered');
        $this->remove_from_failed($image_url);

        wp_send_json_success(['status' => 'recovered', 'message' => 'Recovered: ' . basename($local_full_path)]);
    }

    public function ajax_clear_results() {
        check_ajax_referer('swir_nonce', 'nonce');
        delete_option('swir_stats');
        delete_option('swir_failed_list');
        wp_send_json_success();
    }

    private function update_stats($type, $total = null) {
        $stats = get_option('swir_stats', ['total' => 0, 'recovered' => 0, 'skipped' => 0, 'failed' => 0]);
        if ($total !== null) {
            $stats['total'] = $total;
        } else {
            $stats[$type]++;
        }
        update_option('swir_stats', $stats);
    }

    private function add_to_failed($url, $timestamp) {
        $list = get_option('swir_failed_list', []);
        $list[$url] = ['url' => $url, 'timestamp' => $timestamp];
        update_option('swir_failed_list', $list);
        $this->update_stats('failed');
    }

    private function remove_from_failed($url) {
        $list = get_option('swir_failed_list', []);
        if (isset($list[$url])) {
            unset($list[$url]);
            update_option('swir_failed_list', $list);
            // Note: we don't decrement failed stat here, the JS will handle the sync or we can do it here
            $stats = get_option('swir_stats');
            if ($stats && isset($stats['failed']) && $stats['failed'] > 0) {
                $stats['failed']--;
                update_option('swir_stats', $stats);
            }
        }
    }

    /* --- Media Library Integration --- */

    public function add_media_column($columns) {
        $columns['swir_action'] = __('Wayback', 'smjrifle-wayback-image-recover');
        return $columns;
    }

    public function render_media_column($column_name, $id) {
        if ($column_name !== 'swir_action') return;
        
        echo sprintf(
            '<button class="button swir-fetch-single" data-id="%d" title="%s">%s</button>',
            $id,
            esc_attr__('Restore from Wayback Machine', 'smjrifle-wayback-image-recover'),
            esc_html__('Fetch', 'smjrifle-wayback-image-recover')
        );
    }

    public function add_media_edit_button($form_fields, $post) {
        $form_fields['swir_fetch'] = [
            'label' => __('Wayback Machine', 'smjrifle-wayback-image-recover'),
            'input' => 'html',
            'html'  => sprintf(
                '<button type="button" class="button swir-fetch-single" data-id="%d">%s</button><p class="description">%s</p>',
                $post->ID,
                esc_html__('Fetch Original from Wayback', 'smjrifle-wayback-image-recover'),
                esc_html__('Downloads the original file from Wayback Machine if it is missing or corrupted.', 'smjrifle-wayback-image-recover')
            )
        ];
        return $form_fields;
    }

    public function ajax_fetch_single() {
        check_ajax_referer('swir_nonce', 'nonce');
        
        $attachment_id = intval($_POST['attachment_id']);
        if (!$attachment_id) wp_send_json_error(__('Invalid Attachment ID', 'smjrifle-wayback-image-recover'));

        $file_path = get_attached_file($attachment_id);
        if (!$file_path) wp_send_json_error(__('Could not find file path for this attachment.', 'smjrifle-wayback-image-recover'));

        $relative_path = str_replace(ABSPATH, '', $file_path);
        $domain = get_option('swir_domain_name');
        if (!$domain) wp_send_json_error(__('Please set a domain name in the settings first.', 'smjrifle-wayback-image-recover'));

        $original_url = 'http://' . $domain . '/' . ltrim($relative_path, '/');
        
        // Get availability/timestamp
        $availability_url = "http://archive.org/wayback/available?url=" . urlencode($original_url);
        $response = wp_remote_get($availability_url, ['timeout' => 30]);
        
        if (is_wp_error($response)) {
            wp_send_json_error(__('Wayback Availability API Error: ', 'smjrifle-wayback-image-recover') . $response->get_error_message());
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (empty($data['archived_snapshots']['closest'])) {
            wp_send_json_error(__('No snapshots found for this image in Wayback Machine.', 'smjrifle-wayback-image-recover'));
        }

        $timestamp = $data['archived_snapshots']['closest']['timestamp'];
        
        // Reuse existing recovery logic (simplified for single)
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $wayback_url = "https://web.archive.org/web/{$timestamp}id_/{$original_url}";
        $tmp = download_url($wayback_url, 30);

        if (is_wp_error($tmp)) {
            wp_send_json_error(__('Download failed: ', 'smjrifle-wayback-image-recover') . $tmp->get_error_message());
        }

        // Overwrite
        $dir = dirname($file_path);
        if (!file_exists($dir)) wp_mkdir_p($dir);

        if (@copy($tmp, $file_path)) {
            @unlink($tmp);
            
            // Regenerate thumbnails
            $attach_data = wp_generate_attachment_metadata($attachment_id, $file_path);
            wp_update_attachment_metadata($attachment_id, $attach_data);
            
            wp_send_json_success(__('Successfully restored from Wayback Machine!', 'smjrifle-wayback-image-recover'));
        } else {
            @unlink($tmp);
            wp_send_json_error(__('Failed to overwrite local file.', 'smjrifle-wayback-image-recover'));
        }
    }
}

new Smjrifle_Wayback_Image_Recover();
