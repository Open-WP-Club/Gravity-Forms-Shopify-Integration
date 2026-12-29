<?php

/**
 * Plugin Name: Gravity Forms Shopify Integration
 * Tested up to: 7.1.4
 * Description: Sends Gravity Forms submissions to Shopify customer database
 * Version: 1.2.0
 * License: GPL-2.0-or-later
 * Text Domain: gravity-forms-shopify-integration
 * Author: Gabriel Kanev
 * Author URI: https://gkanev.com
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * Plugin URI: https://github.com/Open-WP-Club/Gravity-Forms-Shopify-Integration
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

// Prevent direct access
if (!defined('ABSPATH')) {
  exit;
}

class GF_Shopify_Integration
{
  /** A supported Admin API version: Shopify retires each about a year after release. */
  const API_VERSION = '2026-01';

  private $shopify_domain;
  private $admin_api_token;
  private $form_id;

  public function __construct()
  {
    add_action('init', array($this, 'init'));
    add_action('admin_menu', array($this, 'add_admin_menu'));
    add_action('admin_init', array($this, 'settings_init'));

    // Hook into Gravity Forms submission
    add_action('gform_after_submission', array($this, 'handle_form_submission'), 10, 2);

    // Add Settings link to plugins page
    add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_settings_link'));
  }

  public function init()
  {
    // Load settings
    $this->shopify_domain = get_option('gf_shopify_domain');
    $this->admin_api_token = get_option('gf_shopify_token');
    $this->form_id = get_option('gf_shopify_form_id', 1);
  }

  public function add_settings_link($links)
  {
    $settings_link = '<a href="' . esc_url(admin_url('options-general.php?page=gf-shopify-settings')) . '">' . esc_html__('Settings', 'gravity-forms-shopify-integration') . '</a>';
    array_unshift($links, $settings_link);
    return $links;
  }

  /**
   * Log messages for debugging
   */
  private function log($message, $level = 'info')
  {
    // Check if logging is enabled
    if (!get_option('gf_shopify_enable_logging', true)) {
      return;
    }

    $timestamp = current_time('Y-m-d H:i:s');
    $log_entry = "[{$timestamp}] GF Shopify ({$level}): {$message}";

    // WordPress debug log
    error_log($log_entry); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- opt-in debug logging

    // Store in custom option for admin display
    $logs = get_option('gf_shopify_debug_logs', array());
    $logs[] = array(
      'timestamp' => $timestamp,
      'level' => $level,
      'message' => $message,
      'date' => current_time('Y-m-d')
    );

    // Keep only last 100 log entries
    if (count($logs) > 100) {
      $logs = array_slice($logs, -100);
    }

    update_option('gf_shopify_debug_logs', $logs);

    // Clean old logs based on retention period
    $this->clean_old_logs();
  }

  /**
   * Clean logs older than retention period
   */
  private function clean_old_logs()
  {
    $retention_days = get_option('gf_shopify_log_retention_days', 7);
    $logs = get_option('gf_shopify_debug_logs', array());
    $cutoff_date = gmdate('Y-m-d', strtotime('-' . absint($retention_days) . ' days'));

    $logs = array_filter($logs, function ($log) use ($cutoff_date) {
      return $log['date'] >= $cutoff_date;
    });

    update_option('gf_shopify_debug_logs', array_values($logs));
  }

  public function add_admin_menu()
  {
    add_options_page(
      'Gravity Forms Shopify Settings',
      'GF Shopify',
      'manage_options',
      'gf-shopify-settings',
      array($this, 'settings_page')
    );
  }

  public function settings_init()
  {
    register_setting('gf_shopify_settings', 'gf_shopify_domain');
    register_setting('gf_shopify_settings', 'gf_shopify_token');
    register_setting('gf_shopify_settings', 'gf_shopify_form_id');
    register_setting('gf_shopify_settings', 'gf_shopify_customer_tags');
    register_setting('gf_shopify_settings', 'gf_shopify_enable_logging');
    register_setting('gf_shopify_settings', 'gf_shopify_log_retention_days');
    register_setting(
      'gf_shopify_settings',
      'gf_shopify_keep_data',
      array(
        'type'              => 'string',
        'default'           => 'no',
        'sanitize_callback' => static fn( $value ) => 'yes' === $value ? 'yes' : 'no',
      )
    );
  }

  public function settings_page()
  {
    // Handle clear logs action
    if (isset($_GET['clear_logs'], $_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'gf_shopify_clear_logs')) {
      delete_option('gf_shopify_debug_logs');
      echo '<div class="notice notice-success"><p>Debug logs cleared successfully.</p></div>';
    }

?>
    <div class="wrap">
      <h1>Gravity Forms Shopify Integration Settings</h1>

      <style>
        .gf-shopify-container {
          display: flex;
          gap: 20px;
        }

        .gf-shopify-main {
          flex: 2;
        }

        .gf-shopify-sidebar {
          flex: 1;
          min-width: 400px;
        }

        .gf-shopify-card {
          background: #fff;
          border: 1px solid #ccd0d4;
          box-shadow: 0 1px 1px rgba(0, 0, 0, .04);
          padding: 20px;
          margin-bottom: 20px;
        }

        .gf-shopify-logs {
          max-height: 300px;
          overflow-y: auto;
          background: #f9f9f9;
          padding: 10px;
          font-family: monospace;
          font-size: 12px;
          border: 1px solid #ddd;
        }

        @media (max-width: 1200px) {
          .gf-shopify-container {
            flex-direction: column;
          }
        }
      </style>

      <div class="gf-shopify-container">
        <div class="gf-shopify-main">
          <div class="gf-shopify-card">
            <form method="post" action="options.php">
              <?php
              settings_fields('gf_shopify_settings');
              do_settings_sections('gf_shopify_settings');
              ?>
              <table class="form-table">
                <tr>
                  <th scope="row">Shopify Domain</th>
                  <td>
                    <input type="text" name="gf_shopify_domain" value="<?php echo esc_attr($this->shopify_domain); ?>" class="regular-text" placeholder="your-store.myshopify.com" />
                    <p class="description">Your Shopify store domain (without https://)</p>
                  </td>
                </tr>
                <tr>
                  <th scope="row">Admin API Access Token</th>
                  <td>
                    <input type="password" name="gf_shopify_token" value="<?php echo esc_attr($this->admin_api_token); ?>" class="regular-text" />
                    <p class="description">Create a private app in Shopify Admin with customer read/write permissions</p>
                  </td>
                </tr>
                <tr>
                  <th scope="row">Gravity Form ID</th>
                  <td>
                    <input type="number" name="gf_shopify_form_id" value="<?php echo esc_attr($this->form_id); ?>" class="small-text" />
                    <p class="description">The ID of the Gravity Form to integrate</p>
                  </td>
                </tr>
                <tr>
                  <th scope="row">Customer Tags</th>
                  <td>
                    <input type="text" name="gf_shopify_customer_tags" value="<?php echo esc_attr(get_option('gf_shopify_customer_tags', 'newsletter')); ?>" class="regular-text" />
                    <p class="description">Comma-separated tags to add to customers (e.g., newsletter,subscriber)</p>
                  </td>
                </tr>
                <tr>
                  <th scope="row">Enable Debug Logging</th>
                  <td>
                    <label>
                      <input type="checkbox" name="gf_shopify_enable_logging" value="1" <?php checked(get_option('gf_shopify_enable_logging', true)); ?> />
                      Enable detailed logging for troubleshooting
                    </label>
                  </td>
                </tr>
                <tr>
                  <th scope="row">Log Retention (Days)</th>
                  <td>
                    <input type="number" name="gf_shopify_log_retention_days" value="<?php echo esc_attr(get_option('gf_shopify_log_retention_days', 7)); ?>" class="small-text" min="1" max="30" />
                    <p class="description">Automatically delete logs older than this many days (1-30)</p>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><?php esc_html_e( 'Uninstall', 'gravity-forms-shopify-integration' ); ?></th>
                  <td>
                    <label>
                      <input type="checkbox" name="gf_shopify_keep_data" value="yes" <?php checked( 'yes', get_option( 'gf_shopify_keep_data' ) ); ?> />
                      <?php esc_html_e( 'Keep data when the plugin is deleted', 'gravity-forms-shopify-integration' ); ?>
                    </label>
                    <p class="description"><?php esc_html_e( 'When unticked, deleting the plugin from the Plugins screen also removes its settings and data.', 'gravity-forms-shopify-integration' ); ?></p>
                  </td>
                </tr>
              </table>
              <?php submit_button(); ?>
            </form>
          </div>

          <div class="gf-shopify-card">
            <h2>Setup Instructions</h2>
            <ol>
              <li><strong>Create Shopify Private App:</strong>
                <ul>
                  <li>Go to your Shopify Admin → Apps → App and sales channel settings</li>
                  <li>Click "Develop apps" → "Create an app"</li>
                  <li>Configure Admin API scopes: <code>read_customers, write_customers</code></li>
                  <li>Install the app and copy the Admin API access token</li>
                </ul>
              </li>
              <li><strong>Form Requirements:</strong>
                <ul>
                  <li>Your Gravity Form must have an email field</li>
                  <li>Optional: Add first name and last name fields</li>
                </ul>
              </li>
              <li><strong>Test the integration:</strong>
                <ul>
                  <li>Submit your form and check Shopify Admin → Customers</li>
                  <li>Verify the customer is created with the specified tags</li>
                </ul>
              </li>
            </ol>
          </div>
        </div>

        <div class="gf-shopify-sidebar">
          <div class="gf-shopify-card">
            <h3>Configuration Status</h3>
            <ul>
              <li><strong>Shopify Domain:</strong> <?php echo !empty($this->shopify_domain) ? '✅ Set (' . esc_html($this->shopify_domain) . ')' : '❌ Missing'; ?></li>
              <li><strong>API Token:</strong> <?php echo !empty($this->admin_api_token) ? '✅ Set' : '❌ Missing'; ?></li>
              <li><strong>Form ID:</strong> <?php echo esc_html($this->form_id); ?></li>
              <li><strong>Gravity Forms:</strong> <?php echo class_exists('GFForms') ? '✅ Active' : '❌ Not Found'; ?></li>
              <li><strong>Debug Logging:</strong> <?php echo get_option('gf_shopify_enable_logging', true) ? '✅ Enabled' : '❌ Disabled'; ?></li>
            </ul>
          </div>

          <div class="gf-shopify-card">
            <h3>Recent Activity Logs</h3>
            <div class="gf-shopify-logs">
              <?php
              if (!get_option('gf_shopify_enable_logging', true)) {
                echo '<p style="color: #d63638;">⚠️ Logging is currently disabled. Enable it above to see debug information.</p>';
              } else {
                $logs = get_option('gf_shopify_debug_logs', array());
                if (empty($logs)) {
                  echo '<p>No activity logs yet. Submit a form to see debug information.</p>';
                } else {
                  $logs = array_reverse(array_slice($logs, -20)); // Show last 20, newest first
                  foreach ($logs as $log) {
                    $level_color = array(
                      'error' => '#d63638',
                      'success' => '#00a32a',
                      'info' => '#0073aa'
                    );
                    $color = $level_color[$log['level']] ?? '#333';
                    echo '<div style="margin-bottom: 5px; color: ' . esc_attr($color) . ';">';
                    echo '<strong>' . esc_html($log['timestamp']) . '</strong> [' . esc_html(strtoupper($log['level'])) . '] ';
                    echo esc_html($log['message']);
                    echo '</div>';
                  }
                }
              }
              ?>
            </div>
            <p style="margin-top: 10px;">
              <a href="<?php echo esc_url(wp_nonce_url(admin_url('options-general.php?page=gf-shopify-settings&clear_logs=1'), 'gf_shopify_clear_logs')); ?>"
                class="button"
                onclick="return confirm('Are you sure you want to clear all logs?');">Clear Logs</a>
            </p>
          </div>
        </div>
      </div>
    </div>
<?php
  }

  public function handle_form_submission($entry, $form)
  {
    $this->log("Form submission received - Form ID: {$form['id']} (Target: {$this->form_id})");

    // Only process the specified form
    if ($form['id'] != $this->form_id) {
      $this->log("Skipping form - ID mismatch");
      return;
    }

    $this->log("Processing form submission - Entry ID: {$entry['id']}");

    // Get email from form submission
    $email = $this->get_field_value($entry, $form, 'email');
    if (empty($email)) {
      $this->log('No email found in form submission', 'error');
      $this->log('Available entry fields: ' . implode(', ', array_keys($entry)));
      return;
    }

    $this->log("Email found: {$email}");

    // Get optional name fields
    $first_name = $this->get_field_value($entry, $form, 'name.3') ?: $this->get_field_value($entry, $form, 'text');
    $last_name = $this->get_field_value($entry, $form, 'name.6') ?: '';

    $this->log("Name fields - First: '{$first_name}', Last: '{$last_name}'");

    // Send to Shopify
    $result = $this->create_shopify_customer($email, $first_name, $last_name);

    if ($result) {
      $this->log("Successfully created/updated customer: {$email}", 'success');
    } else {
      $this->log("Failed to create/update customer: {$email}", 'error');
    }
  }

  private function get_field_value($entry, $form, $field_type)
  {
    foreach ($form['fields'] as $field) {
      if (
        $field->type === $field_type ||
        ($field_type === 'email' && $field->type === 'email') ||
        ($field_type === 'name.3' && $field->type === 'name' && isset($entry[$field->id . '.3'])) ||
        ($field_type === 'name.6' && $field->type === 'name' && isset($entry[$field->id . '.6'])) ||
        ($field_type === 'text' && $field->type === 'text')
      ) {

        if ($field_type === 'name.3') {
          return $entry[$field->id . '.3'] ?? '';
        } elseif ($field_type === 'name.6') {
          return $entry[$field->id . '.6'] ?? '';
        } else {
          return $entry[$field->id] ?? '';
        }
      }
    }
    return '';
  }

  /**
   * Clean and validate Shopify domain format
   */
  private function clean_shopify_domain($domain)
  {
    if (empty($domain)) {
      return false;
    }

    // Remove protocol if present
    $domain = preg_replace('#^https?://#', '', $domain);

    // Remove trailing slash
    $domain = rtrim($domain, '/');

    // Validate format: should end with .myshopify.com
    if (!preg_match('/^[a-zA-Z0-9\-]+\.myshopify\.com$/', $domain)) {
      return false;
    }

    return $domain;
  }

  /**
   * Send one Admin API request.
   *
   * @return array{code:int,body:string,data:mixed}|null null when the request failed to send
   */
  private function shopify_request($method, $domain, $path, $body = null)
  {
    $url = 'https://' . $domain . '/admin/api/' . self::API_VERSION . '/' . $path;
    $args = array(
      'method' => $method,
      'timeout' => 30,
      'redirection' => 0,
      'headers' => array(
        'Content-Type' => 'application/json',
        'X-Shopify-Access-Token' => $this->admin_api_token,
      ),
    );
    if ($body !== null) {
      $args['body'] = wp_json_encode($body);
    }

    $this->log("Sending {$method} request to: {$url}");
    $response = wp_remote_request($url, $args);
    if (is_wp_error($response)) {
      $this->log('HTTP error: ' . $response->get_error_message(), 'error');
      return null;
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $raw = (string) wp_remote_retrieve_body($response);
    $this->log("API Response - HTTP Code: {$code}" . ($raw !== '' ? ' - ' . substr($raw, 0, 500) : ''));
    return array('code' => $code, 'body' => $raw, 'data' => json_decode($raw, true));
  }

  /**
   * The consent the form gives: the visitor opted in once, without a
   * confirmation email, so it is a single opt-in.
   */
  private function email_marketing_consent()
  {
    return array(
      'state' => 'subscribed',
      'opt_in_level' => 'single_opt_in',
      'consent_updated_at' => gmdate('c'),
    );
  }

  private function create_shopify_customer($email, $first_name = '', $last_name = '')
  {
    if (empty($this->shopify_domain) || empty($this->admin_api_token)) {
      $this->log('Missing Shopify configuration - Domain: ' . (!empty($this->shopify_domain) ? 'OK' : 'MISSING') .
        ', Token: ' . (!empty($this->admin_api_token) ? 'OK' : 'MISSING'), 'error');
      return false;
    }

    $this->log("Creating Shopify customer for: {$email}");

    // Clean and validate domain
    $clean_domain = $this->clean_shopify_domain($this->shopify_domain);
    if (!$clean_domain) {
      $this->log("Invalid Shopify domain format: {$this->shopify_domain}", 'error');
      return false;
    }

    $tags = implode(', ', array_filter(array_map('trim', explode(',', (string) get_option('gf_shopify_customer_tags', 'newsletter')))));
    $this->log("Tags to apply: {$tags}");

    $result = $this->shopify_request('POST', $clean_domain, 'customers.json', array(
      'customer' => array(
        'email' => $email,
        'first_name' => $first_name,
        'last_name' => $last_name,
        'tags' => $tags,
        'email_marketing_consent' => $this->email_marketing_consent(),
      ),
    ));
    if ($result === null) {
      return false;
    }

    if ($result['code'] === 201) {
      $this->log("Customer created successfully", 'success');
      return true;
    }
    if ($result['code'] === 422) {
      $this->log("Customer might already exist (422), trying to update");
      return $this->update_existing_customer($clean_domain, $email, $tags);
    }
    $this->log("API Error - HTTP {$result['code']}: {$result['body']}", 'error');
    return false;
  }

  private function update_existing_customer($clean_domain, $email, $tags)
  {
    $this->log("Searching for existing customer: {$email}");

    // The query must be URL-encoded: a "+" in an email would become a space.
    $result = $this->shopify_request('GET', $clean_domain, 'customers/search.json?query=' . rawurlencode('email:' . $email) . '&fields=id,email,tags');
    if ($result === null) {
      return false;
    }
    if ($result['code'] !== 200) {
      $this->log("Failed to search for customer - HTTP {$result['code']}: {$result['body']}", 'error');
      return false;
    }

    // Search is fuzzy: take only the customer with exactly this email.
    $customer = null;
    foreach ((array) ($result['data']['customers'] ?? array()) as $candidate) {
      if (isset($candidate['email']) && strcasecmp($candidate['email'], $email) === 0) {
        $customer = $candidate;
        break;
      }
    }
    if (!$customer) {
      $this->log("Customer not found in search results", 'error');
      return false;
    }

    $customer_id = (int) $customer['id'];
    $this->log("Found existing customer with ID: {$customer_id}");

    // Keep the customer's tags and add ours.
    $all_tags = array_unique(array_filter(array_map('trim', array_merge(
      explode(',', (string) ($customer['tags'] ?? '')),
      explode(',', $tags)
    ))));

    $result = $this->shopify_request('PUT', $clean_domain, "customers/{$customer_id}.json", array(
      'customer' => array(
        'id' => $customer_id,
        'tags' => implode(', ', $all_tags),
        'email_marketing_consent' => $this->email_marketing_consent(),
      ),
    ));
    if ($result !== null && $result['code'] === 200) {
      $this->log("Updated existing customer marketing preferences", 'success');
      return true;
    }
    if ($result !== null) {
      $this->log("Failed to update customer marketing preferences - HTTP {$result['code']}: {$result['body']}", 'error');
    }
    return false;
  }
}

// Initialize the plugin
new GF_Shopify_Integration();

// Gravity Forms is a commercial plugin, so it cannot be a Requires Plugins
// dependency: without it, nothing is sent and the admin is told why.
add_action('admin_notices', function () {
  if (class_exists('GFForms') || !current_user_can('activate_plugins')) {
    return;
  }
  echo '<div class="notice notice-warning"><p>' . esc_html__('Gravity Forms Shopify Integration needs Gravity Forms to be installed and active.', 'gravity-forms-shopify-integration') . '</p></div>';
});
