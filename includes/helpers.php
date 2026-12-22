<?php

/**
 * Load google fonts.
 */

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

class Image_Comparison_Helper
{

    private static $instance;

    /**
     * Registers the plugin.
     */
    public static function register()
    {
        if (null === self::$instance) {
            self::$instance = new self;
        }
        return self::$instance;
    }

    /**
     * The Constructor.
     */
    public function __construct()
    {
        add_action('admin_enqueue_scripts', array($this, 'enqueues'));
    }

    /**
     * Load fonts.
     *
     * @access public
     */
    public function enqueues($hook)
    {
        global $pagenow;

        /**
         * Only for admin add/edit pages/posts
         */
        $query_string = isset($_SERVER['QUERY_STRING']) ? sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING'])) : '';

        if ($pagenow == 'post-new.php' || $pagenow == 'post.php' || $pagenow == 'site-editor.php' || ($pagenow == 'themes.php' && !empty($query_string) && strpos($query_string, 'gutenberg-edit-site') !== false)) {

            $controls_asset_path = EB_IMAGE_COMPARISON_BLOCKS_ADMIN_PATH . '/dist/controls.asset.php';
            if (!file_exists($controls_asset_path)) {
                return;
            }

            $controls_dependencies = require $controls_asset_path;
            if (!is_array($controls_dependencies)) {
                return;
            }

            $controls_deps    = isset($controls_dependencies['dependencies']) && is_array($controls_dependencies['dependencies']) ? $controls_dependencies['dependencies'] : array();
            $controls_version = isset($controls_dependencies['version']) ? $controls_dependencies['version'] : EB_IMAGE_COMPARISON_BLOCKS_VERSION;

            /**
             * The controls bundle contains Babel-compiled `async`/`await` (the font picker
             * requests `/wp/v2/font-families`), which resolves `window.regeneratorRuntime`
             * at call time. DependencyExtractionWebpackPlugin externalises that global but
             * emits `wp-polyfill` instead of the `regenerator-runtime` handle, because
             * wp-polyfill used to bundle it. WordPress 7.1's wp-polyfill no longer does, so
             * without this the font picker throws "Cannot read properties of undefined
             * (reading 'mark')" the moment the Typography panel is opened.
             */
            if (!in_array('regenerator-runtime', $controls_deps, true)) {
                $controls_deps[] = 'regenerator-runtime';
            }

            wp_register_script(
                "eb-image-comparison-blocks-controls-util",
                EB_IMAGE_COMPARISON_BLOCKS_ADMIN_URL . '/dist/controls.js',
                $controls_deps,
                $controls_version,
                true
            );

            /*
             * `ImageComparisonLocalize`, not `EssentialBlocksLocalize`.
             *
             * wp_localize_script() prints a plain global `var`. Every Essential
             * Blocks plugin printed the same name, so the last one printed replaced
             * everyone else's data, and the controls bundles read it lazily, long
             * after every `-js-extra` block has run. The build rebinds the bundle's
             * free `EssentialBlocksLocalize` / `eb_conditional_localize` references
             * onto `ImageComparisonLocalize` / `ImageComparisonConditionalLocalize`
             * (config/localize.js, config/modules.webpack.config.js); keep the
             * names in sync.
             */
            wp_localize_script('eb-image-comparison-blocks-controls-util', 'ImageComparisonLocalize', array(
                'eb_wp_version' => (float) get_bloginfo('version'),
                'rest_rootURL' => get_rest_url(),
                // StyleComponent builds the editor media queries from this; without
                // it they become `max-width: undefinedpx` and the browser drops every
                // tablet and mobile rule.
                'responsiveBreakpoints' => self::get_responsive_breakpoints(),
                // The controls bundle builds image and asset paths from this.
                'eb_plugins_url'        => EB_IMAGE_COMPARISON_BLOCKS_ADMIN_URL,
                // typography-control-v2 hides the Google font list only on "false".
                'googleFont'            => 'true',
                // ebConditionalRegisterBlockType() destructures `all_blocks` and
                // supportPanel indexes `all_blocks_default`; both must be objects.
                'all_blocks'            => (object) array(),
                'all_blocks_default'    => (object) array(),
            ));

            if ($pagenow == 'post-new.php' || $pagenow == 'post.php') {
                wp_localize_script('eb-image-comparison-blocks-controls-util', 'ImageComparisonConditionalLocalize', array(
                    'editor_type' => 'edit-post'
                ));
            } else if ($pagenow == 'site-editor.php' || $pagenow == 'themes.php') {
                wp_localize_script('eb-image-comparison-blocks-controls-util', 'ImageComparisonConditionalLocalize', array(
                    'editor_type' => 'edit-site'
                ));
            }

            /**
             * Every Essential Blocks standalone plugin registers the same
             * `editor.BlockEdit` / `essential-blocks/global` filter from its own
             * bundled copy of the controls library. @wordpress/hooks stacks
             * same-namespace handlers instead of replacing them, so with more
             * than one of these plugins active the advanced-controls HOC wraps
             * each block repeatedly and the copies loop against each other until
             * React aborts with "Maximum update depth exceeded". Keep one.
             */
            wp_enqueue_script(
                'eb-image-comparison-global-filter-dedupe',
                EB_IMAGE_COMPARISON_BLOCKS_ADMIN_URL . 'assets/js/eb-global-filter-dedupe.js',
                array('wp-hooks', 'wp-dom-ready'),
                EB_IMAGE_COMPARISON_BLOCKS_VERSION,
                true
            );

            /**
             * `$controls_version` is the hash of the *script* build, so a
             * stylesheet-only change ships under an unchanged `?ver=` and every
             * browser keeps serving the cached copy. Version the stylesheet by
             * its own mtime so CSS fixes actually reach the editor.
             */
            $controls_css_path    = EB_IMAGE_COMPARISON_BLOCKS_ADMIN_PATH . '/dist/controls.css';
            $controls_css_version = file_exists($controls_css_path) ? (string) filemtime($controls_css_path) : $controls_version;

            wp_enqueue_style(
                'image-comparison-controls-css',
                EB_IMAGE_COMPARISON_BLOCKS_ADMIN_URL . '/dist/controls.css',
                array('essential-blocks-animation'),
                $controls_css_version,
                'all'
            );
        }
    }

    /**
     * Responsive breakpoints handed to the editor controls.
     *
     * Defaults match the values the frontend style handler generates against
     * (lib/style-handler/style-handler.php: tablet 1024, mobile 767), so the
     * editor preview and the frontend stay in agreement. If Essential Blocks is
     * active and the user has customised its breakpoints, honour that instead.
     *
     * @return array{tablet:int,mobile:int}
     */
    public static function get_responsive_breakpoints()
    {
        $breakpoints = array(
            'tablet' => 1024,
            'mobile' => 767,
        );

        $eb_settings = get_option('eb_settings', array());
        if (empty($eb_settings['responsiveBreakpoints'])) {
            return $breakpoints;
        }

        $saved = $eb_settings['responsiveBreakpoints'];
        if (is_string($saved)) {
            $saved = json_decode($saved, true);
        }
        if (!is_array($saved)) {
            return $breakpoints;
        }

        // Validate before casting: absint() would turn a negative width into a
        // positive one, so -5 must be rejected outright rather than become 5.
        foreach (array('tablet', 'mobile') as $device) {
            if (isset($saved[$device]) && is_numeric($saved[$device]) && (int) $saved[$device] > 0) {
                $breakpoints[$device] = (int) $saved[$device];
            }
        }

        return $breakpoints;
    }

    public static function get_block_register_path($blockname, $blockPath)
    {
        /**
         * A float cast breaks on two-digit minors ("5.10" casts to 5.1) and on
         * majors above 9, so the comparison is done with version_compare().
         * `< 5.7` is the exact equivalent of the original `<= 5.6` intent.
         */
        if (version_compare(get_bloginfo('version'), '5.7', '<')) {
            return $blockname;
        } else {
            return $blockPath;
        }
    }
}
Image_Comparison_Helper::register();
