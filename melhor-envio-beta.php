<?php
/*
Plugin Name: Melhor Envio
Plugin URI: https://melhorenvio.com.br
Description: Cotação, compra de etiquetas e gestão de fretes, com conexão automática à sua conta Melhor Envio e toda a gestão centralizada em um painel integrado.
Version: 3.0.9
Author: Melhor Envio
Author URI: https://melhorenvio.com.br
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html
Text Domain: melhor-envio-cotacao
Requires Plugins: woocommerce
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 4.0
WC tested up to: 11.2
Domain Path: /languages
*/

/**
 * Copyright (c) 2022 Melhor Envio. All rights reserved.
 *
 * Released under the GPL license
 * http://www.opensource.org/licenses/gpl-license.php
 *
 * This is an add-on for WordPress
 * http://wordpress.org/
 *
 * **********************************************************************
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA
 * **********************************************************************
 */

// don't call the file directly
if (!defined('ABSPATH')) exit;

// check if the composer packages are installed
if (!file_exists(__DIR__ . '/vendor/autoload.php')) {
    add_action( 'admin_notices', function () {
        $class = 'notice notice-error';
        $message = 'Erro ao ativar o plugin da Melhor Envio: a pasta <code>vendor</code> não foi localizada no plugin.';
        printf('<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ));
    } );
    return false;
}

require_once __DIR__ . '/vendor/autoload.php';

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use MelhorEnvio\Controllers\ShowCalculatorProductPage;
use MelhorEnvio\Models\CalculatorShow;
use MelhorEnvio\Models\Version;
use MelhorEnvio\Services\CheckHealthService;
use MelhorEnvio\Services\ClearDataStored;
use MelhorEnvio\Services\RolesService;
use MelhorEnvio\Services\RouterService;
use MelhorEnvio\Services\ShortCodeService;
use MelhorEnvio\Services\TrackingService;
use MelhorEnvio\Services\ListPluginsIncompatiblesService;
use MelhorEnvio\Services\SessionNoticeService;
use MelhorEnvio\Helpers\SessionHelper;
use MelhorEnvio\Helpers\EscapeAllowedTags;
use MelhorEnvio\Services\Quotation\QuotationTokenRenewalScheduler;

/**
 * Melhor_Envio_Plugin class
 *
 * @class Melhor_Envio_Plugin The class that starts the plugin
 */
final class Melhor_Envio_Plugin
{
    /**
     * Plugin version
     *
     * @var string
     */
    public $version;

    /**
     * Holds various class instances
     *
     * @var array
     */
    private $container = array();

    /**
     * Constructor for the Melhor_Envio_Plugin class
     *
     * Sets up all the appropriate hooks and actions
     * within our plugin.
     */
    public function __construct()
    {
        $this->version = Version::VERSION;

        $this->define_constants();

        register_activation_hook(__FILE__, array($this, 'activate'));

        register_deactivation_hook(__FILE__, array(QuotationTokenRenewalScheduler::class, 'onPluginDeactivation'));

        add_action('plugins_loaded', array($this, 'init_plugin'), 9, false);

        add_filter('plugin_action_links_' . plugin_basename(__FILE__), array($this, 'add_action_links'));
    }

    /**
     * Add "Settings" link on plugins page
     *
     * @param array $links
     *
     * @return array
     */
    public function add_action_links($links)
    {
        $isIntegrador = \MelhorEnvio\Services\Admin\PluginModeService::isIntegradorMode();

        $slug = $isIntegrador ? 'admin.php?page=melhor-integrador' : 'admin.php?page=melhor-envio';

        $settings_link = sprintf(
            '<a href="%s">%s</a>',
            esc_url(admin_url($slug)),
            esc_html__('Configurações', 'melhor-envio-cotacao')
        );

        array_unshift($links, $settings_link);

        $target_mode = $isIntegrador ? 'legacy' : 'integrador';
        $mode_url = wp_nonce_url(
            admin_url('admin-post.php?action=melhor_envio_set_mode&mode=' . $target_mode),
            'melhor_envio_mode_nonce'
        );
        $links[] = sprintf(
            '<a href="%s">%s</a>',
            esc_url($mode_url),
            $isIntegrador
                ? esc_html__('Voltar para versão anterior', 'melhor-envio-cotacao')
                : esc_html__('Migrar para nova versão', 'melhor-envio-cotacao')
        );

        return $links;
    }

    /**
     * Initializes the Melhor_Envio_Plugin() class
     *
     * Checks for an existing Melhor_Envio_Plugin() instance
     * and if it doesn't find one, creates it.
     */
    public static function init()
    {

        static $instance = false;

        if (!$instance) {
            $instance = new self();
        }

        return $instance;
    }

    /**
     * Magic getter to bypass referencing plugin.
     *
     * @param $prop
     *
     * @return mixed
     */
    public function __get($prop)
    {
        if (array_key_exists($prop, $this->container)) {
            return $this->container[$prop];
        }

        return $this->{$prop};
    }

    /**
     * Magic isset to bypass referencing plugin.
     *
     * @param $prop
     *
     * @return mixed
     */
    public function __isset($prop)
    {
        return isset($this->{$prop}) || isset($this->container[$prop]);
    }

    /**
     * Define the constants
     *
     * @return void
     */
    public function define_constants()
    {
        define('MELHORENVIO_VERSION', $this->version);
        define('MELHORENVIO_FILE', __FILE__);
        define('MELHORENVIO_PATH', dirname(MELHORENVIO_FILE));
        define('MELHORENVIO_INCLUDES', MELHORENVIO_PATH . '/legacy/includes');
        define('MELHORENVIO_URL', plugins_url('', MELHORENVIO_FILE));
        define('MELHORENVIO_ASSETS', MELHORENVIO_URL . '/legacy/assets');
    }

    /**
     * Load the plugin after all plugis are loaded
     *
     * @return void
     */
    public function init_plugin()
    {
        update_option('melhor_integrador_base_url', 'https://woocommerceenvios.com');

        ( new \MelhorEnvio\Plugin() )->boot();
        $this->includes();
        $this->init_hooks();

        $pathPlugins = get_option('melhor_envio_path_plugins');
        if (!$pathPlugins) {
            $pathPlugins =  WP_PLUGIN_DIR;
        }

        if (is_admin()) {
            if (!\MelhorEnvio\Services\Admin\PluginModeService::isIntegradorMode()) {
                (new SessionNoticeService())->showNotices();
            }
            $result = (new CheckHealthService())->checkPathPlugin($pathPlugins);

            if (!empty($result['errors'])) {
                return false;
            }
        }
    }

    /**
     * Placeholder for activation function
     *
     * Nothing being called here yet.
     */
    public function activate()
    {
        $installed = get_option('melhorenvio_installed');

        if (!$installed) {
            update_option('melhorenvio_installed', time());
        }

        update_option('melhorenvio_version', MELHORENVIO_VERSION);

        add_option('melhor_envio_integrador_me_api_url', 'https://melhorenvio.com.br');

        (new ClearDataStored())->clear();
    }

    /**
     * Include the required files
     *
     * @return void
     */
    public function includes()
    {
        try {
            require_once MELHORENVIO_INCLUDES . '/class-assets.php';

            if ($this->is_request('admin')) {
                if (!\MelhorEnvio\Services\Admin\PluginModeService::isIntegradorMode()) {
                    require_once MELHORENVIO_INCLUDES . '/class-admin.php';
                }
            }

            if ($this->is_request('frontend')) {
                require_once MELHORENVIO_INCLUDES . '/class-frontend.php';
            }

            if ($this->is_request('rest')) {
                require_once MELHORENVIO_INCLUDES . '/class-rest-api.php';
            }
        } catch (\Exception $e) {
            add_action('admin_notices', function ($e) {
                echo wp_kses(sprintf('<div class="error">
                    <p>%s</p>
                </div>', $e->getMessage()), EscapeAllowedTags::allow_tags(["div", "p"]));
            });
            return false;
        }
    }

    /**
     * Initialize the hooks
     *
     * @return void
     */
    public function init_hooks()
    {
        if (is_admin()) {
            (new CheckHealthService())->init();
            (new RolesService())->init();
        }

        add_action('init', array($this, 'init_classes'));
        add_action('init', array($this, 'localization_setup'));

        (new RouterService())->handler();

        require_once dirname(__FILE__) . '/legacy/services_methods/class-wc-melhor-envio-shipping.php';
        foreach (glob(plugin_dir_path(__FILE__) . 'legacy/services_methods/*.php') as $filename) {
            require_once $filename;
        }

        (new TrackingService())->createTrackingColumnOrdersClient();
        $hideCalculator = (new CalculatorShow)->get();
        if ($hideCalculator && ! \MelhorEnvio\Services\Admin\PluginModeService::isIntegradorMode()) {
            (new ShowCalculatorProductPage())->insertCalculator();
        }

        add_filter( 'safe_style_css', function( $styles ) {
            $styles[] = 'display';
            return $styles;
        } );

        if (!\MelhorEnvio\Services\Admin\PluginModeService::isIntegradorMode()) {
            add_filter('woocommerce_shipping_methods', function ($methods) {
                $methods['melhorenvio_correios_pac']  = 'WC_Melhor_Envio_Shipping_Correios_Pac';
                $methods['melhorenvio_correios_sedex']  = 'WC_Melhor_Envio_Shipping_Correios_Sedex';
                $methods['melhorenvio_jadlog_package']  = 'WC_Melhor_Envio_Shipping_Jadlog_Package';
                $methods['melhorenvio_jadlog_package_centralized']  = 'WC_Melhor_Envio_Shipping_Jadlog_Package_Centralized';
                $methods['melhorenvio_jadlog_com']  = 'WC_Melhor_Envio_Shipping_Jadlog_Com';
                $methods['melhorenvio_latam_juntos']  = 'WC_Melhor_Envio_Shipping_Latam_Juntos';
                $methods['melhorenvio_loggi_express']  = 'WC_Melhor_Envio_Shipping_Loggi_Express';
                $methods['melhorenvio_loggi_coleta']  = 'WC_Melhor_Envio_Shipping_Loggi_Coleta';
                $methods['melhorenvio_azul_amanha']  = 'WC_Melhor_Envio_Shipping_Azul_Amanha';
                $methods['melhorenvio_azul_ecommerce']  = 'WC_Melhor_Envio_Shipping_Azul_Ecommerce';
                $methods['melhorenvio_correios_mini']  = 'WC_Melhor_Envio_Shipping_Correios_Mini';
                $methods['melhorenvio_buslog_rodoviario']  = 'WC_Melhor_Envio_Shipping_Buslog_Rodoviario';
                $methods['melhorenvio_jet_standard']  = 'WC_Melhor_Envio_Shipping_JeT_Standard';
                $methods['melhorenvio_totalexpress_standard']  = 'WC_Melhor_Envio_Shipping_TotalExpress_Standard';
                $methods['melhorenvio_totalexpress_etotal']  = 'WC_Melhor_Envio_Shipping_TotalExpress_ETotal';
                return $methods;
            });
        }

        add_filter('woocommerce_package_rates', 'orderingQuotationsByPrice', 10, 2);
        function orderingQuotationsByPrice($rates, $package)
        {
            uasort($rates, function ($a, $b) {
                if ($a == $b) return 0;
                return ($a->cost < $b->cost) ? -1 : 1;
            });
            return $rates;
        }

        add_action('upgrader_process_complete', function () {
            $file = __DIR__ . '/legacy/Services/ClearDataStored.php';
            if (file_exists($file)) {
                require_once $file;
            }
            if (class_exists(\MelhorEnvio\Services\ClearDataStored::class)) {
                (new \MelhorEnvio\Services\ClearDataStored())->clear();
            }
        });

        if (is_admin()) {
            (new ListPluginsIncompatiblesService())->init();
        }

        function load_var_nonce()
        {
            $wpApiSettings = json_encode( array(
                'nonce_configs' => wp_create_nonce( 'save_configurations' ),
                'nonce_orders' => wp_create_nonce( 'orders' ),
                'nonce_tokens' => wp_create_nonce( 'tokens' ),
                'nonce_users' => wp_create_nonce( 'users' ),
                'nonce_mode' => wp_create_nonce( 'melhor_envio_mode_nonce' ),
                'company_total_express' => \MelhorEnvio\Models\ShippingCompany::TOTAL_EXPRESS,
                'service_total_express_standard' => \MelhorEnvio\Models\ShippingService::TOTAL_EXPRESS_STANDARD,
            ) );

            wp_register_script( 'wp-nonce-melhor-evio-wp-api', '' );
            wp_enqueue_script( 'wp-nonce-melhor-evio-wp-api' );
            wp_add_inline_script( 'wp-nonce-melhor-evio-wp-api', "var wpApiSettingsMelhorEnvio = {$wpApiSettings};" );
        }

        add_action( 'admin_enqueue_scripts', 'load_var_nonce');

        add_action('before_woocommerce_init', function(){
            if ( class_exists( FeaturesUtil::class ) ) {
                FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
            }
        });
    }

    /**
     * Instantiate the required classes
     *
     * @return void
     */
    public function init_classes()
    {
        try {
            if ($this->is_request('admin') && !\MelhorEnvio\Services\Admin\PluginModeService::isIntegradorMode()) {
                $this->container['admin'] = new App\Admin();
            }

            if ($this->is_request('rest')) {
                $this->container['rest'] = new App\REST_API();
            }

            add_shortcode('calculadora_melhor_envio', function ($attr) {
                if (isset($attr['product_id'])) {
                    $product = wc_get_product($attr['product_id']);
                    if ($product) {
                        (new ShortCodeService($product))->shortcode();
                    }
                }
            });

            $this->container['assets'] = new App\Assets();
        } catch (\Exception $e) {
            add_action('admin_notices', function () use ($e) {
                echo wp_kses(
                    sprintf('<div class="error">
                    <p>%s</p>
                </div>', $e->getMessage()),
                    EscapeAllowedTags::allow_tags(["div", "p"])
                );
            });

            return false;
        }
    }

    /**
     * Initialize plugin for localization
     *
     * @uses load_plugin_textdomain()
     */
    public function localization_setup()
    {
        load_plugin_textdomain('melhor-envio-cotacao', false, dirname(plugin_basename(__FILE__)) . '/languages/');
    }

    /**
     * What type of request is this?
     *
     * @param  string $type admin, ajax, cron or frontend.
     *
     * @return bool
     */
    private function is_request($type)
    {
        switch ($type) {
            case 'admin':
                return is_admin();

            case 'ajax':
                return defined('DOING_AJAX');

            case 'rest':
                return defined('REST_REQUEST');

            case 'cron':
                return defined('DOING_CRON');

            case 'frontend':
                return (!is_admin() || defined('DOING_AJAX')) && !defined('DOING_CRON');
        }
    }
} // Melhor_Envio_Plugin

Melhor_Envio_Plugin::init();
