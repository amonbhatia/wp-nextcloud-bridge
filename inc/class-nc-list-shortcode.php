<?php
/**
 * Frontend Shortcode: [nextcloud-list]
 *
 * Renders the files of a Nextcloud folder as a plain HTML list with
 * download links. The list is loaded in the browser after the page has
 * appeared (like [nextcloud]), so page caches never serve expired links.
 * Folders are not listed.
 *
 * Usage:
 *   [nextcloud-list path="Documents"]                     — <ul> of all files
 *   [nextcloud-list path="Documents" type="ol"]           — <ol> instead of <ul>
 *   [nextcloud-list path="Documents" extensions="pdf,docx"]
 *   [nextcloud-list path="Reports" orderby="modified" order="desc" limit="5"]
 *   [nextcloud-list path="Reports" show_date="true" date_format="d.m.Y"]
 *
 * Links go through the WordPress download proxy using time-limited tokens
 * scoped to `path`, so Nextcloud credentials are never exposed. As with
 * [nextcloud], a `path` is required for non-admin visitors.
 *
 * Additional list types can be registered via the `wpnc_list_types` filter
 * by mapping a type key to a class extending NC_List.
 *
 * @package WPNC
 */

namespace WPNC;

defined( 'ABSPATH' ) || exit;

class NC_List_Shortcode {

    const SHORTCODE  = 'nextcloud-list';
    const CAPABILITY = 'manage_options';

    /** @var bool Whether the loader script has already been enqueued this page load. */
    private static $enqueued = false;

    public function __construct() {
        add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
    }

    /**
     * Default shortcode attributes.
     */
    public static function defaults(): array {
        return array(
            'path'        => '',
            'type'        => 'ul',
            'orderby'     => 'name',
            'order'       => 'asc',
            'limit'       => 0,
            'extensions'  => '',
            'show_size'   => 'false',
            'show_date'   => 'false',
            'date_format' => '',
            'class'       => '',
            'start'       => '',
            'reversed'    => 'false',
        );
    }

    /**
     * Render the [nextcloud-list] shortcode.
     *
     * Outputs a placeholder only; assets/js/list.js fetches the list via the
     * `wpnc_list` AJAX action after the page has loaded. This keeps cached
     * pages working, because download tokens are generated per request.
     *
     * @param array|string $atts  Shortcode attributes.
     * @return string  HTML output.
     */
    public function render( $atts ): string {
        $atts         = shortcode_atts( self::defaults(), $atts, self::SHORTCODE );
        $atts['path'] = trim( sanitize_text_field( $atts['path'] ), '/' );

        $error = self::access_error( $atts['path'] );
        if ( $error !== '' ) {
            return self::notice( $error );
        }

        $this->enqueue_assets();

        // The signature binds all attributes, so visitors cannot widen the path or drop filters.
        $config = wp_json_encode( $atts );

        return '<div class="wpnc-list-container" data-wpnc-list'
            . ' data-config="' . esc_attr( $config ) . '"'
            . ' data-sig="' . esc_attr( NC_Ajax::sign_list_config( $config ) ) . '">'
            . '<p class="wpnc-list-loading">' . esc_html__( 'Loading…', 'wp-nc-bridge' ) . '</p>'
            . '<noscript><p class="wpnc-noaccess">' . esc_html__( 'Please enable JavaScript to see the file list.', 'wp-nc-bridge' ) . '</p></noscript>'
            . '</div>';
    }

    /**
     * Build the list HTML (called by the `wpnc_list` AJAX handler).
     *
     * @param array $atts  Shortcode attributes, as signed by render().
     * @return string  HTML output.
     */
    public static function render_list( array $atts ): string {
        $can_manage = current_user_can( self::CAPABILITY );

        $atts = array_merge( self::defaults(), array_intersect_key( $atts, self::defaults() ) );
        $path = trim( sanitize_text_field( (string) $atts['path'] ), '/' );

        $error = self::access_error( $path );
        if ( $error !== '' ) {
            return self::notice( $error );
        }

        $renderer = static::get_renderer( $atts );
        if ( ! $renderer ) {
            return $can_manage
                ? self::notice( sprintf( __( 'Unknown list type "%s".', 'wp-nc-bridge' ), $atts['type'] ) )
                : '';
        }

        $client = Nextcloud_Client::from_settings();
        $items  = is_wp_error( $client ) ? $client : $client->list_folder( $path );

        if ( is_wp_error( $items ) ) {
            return self::notice( $can_manage
                ? $items->get_error_message()
                : __( 'The file list is currently unavailable.', 'wp-nc-bridge' ) );
        }

        $items = static::prepare_items( $items, $atts );
        if ( empty( $items ) ) {
            return '<p class="wpnc-list-empty">' . esc_html__( 'No documents found.', 'wp-nc-bridge' ) . '</p>';
        }

        // Visitors get a token scoped to `path`; admins get a nonce, which the proxy verifies for them instead.
        foreach ( $items as &$item ) {
            $file_path   = $path === '' ? $item['name'] : $path . '/' . $item['name'];
            $item['url'] = $can_manage
                ? NC_Ajax::admin_download_url( $file_path )
                : NC_Ajax::public_download_url( $file_path, $path );
        }
        unset( $item );

        return $renderer->render( $items );
    }

    /**
     * Resolve the renderer for the requested list type.
     *
     * @param array $atts  Shortcode attributes.
     * @return NC_List|null
     */
    protected static function get_renderer( array $atts ) {
        /**
         * Filter the available list types.
         *
         * @param array $types  Map of type key => class name extending NC_List.
         */
        $types = apply_filters( 'wpnc_list_types', array(
            'ul' => NC_Unordered_List::class,
            'ol' => NC_Ordered_List::class,
        ) );

        $type  = strtolower( sanitize_key( $atts['type'] ) );
        $class = $types[ $type ] ?? null;

        if ( ! $class || ! class_exists( $class ) || ! is_subclass_of( $class, NC_List::class ) ) {
            return null;
        }

        return new $class( array_merge( $atts, array(
            'show_size'   => filter_var( $atts['show_size'], FILTER_VALIDATE_BOOLEAN ),
            'show_date'   => filter_var( $atts['show_date'], FILTER_VALIDATE_BOOLEAN ),
            'date_format' => sanitize_text_field( $atts['date_format'] ),
        ) ) );
    }

    /**
     * Keep files only, filter by extension, sort and limit.
     *
     * @param array $items  Items from Nextcloud_Client::list_folder().
     * @param array $atts   Shortcode attributes.
     * @return array
     */
    protected static function prepare_items( array $items, array $atts ): array {
        $extensions = array_filter( array_map(
            function ( $ext ) {
                return strtolower( ltrim( trim( $ext ), '.' ) );
            },
            explode( ',', (string) $atts['extensions'] )
        ) );

        $items = array_values( array_filter( $items, function ( $item ) use ( $extensions ) {
            if ( ( $item['type'] ?? '' ) !== 'file' ) {
                return false;
            }
            if ( empty( $extensions ) ) {
                return true;
            }
            return in_array( strtolower( pathinfo( $item['name'], PATHINFO_EXTENSION ) ), $extensions, true );
        } ) );

        $orderby = strtolower( $atts['orderby'] );
        usort( $items, function ( $a, $b ) use ( $orderby ) {
            switch ( $orderby ) {
                case 'modified':
                    return strtotime( $a['modified'] ?? '' ) <=> strtotime( $b['modified'] ?? '' );
                case 'size':
                    return (int) ( $a['size'] ?? 0 ) <=> (int) ( $b['size'] ?? 0 );
                default:
                    return strnatcasecmp( $a['name'], $b['name'] );
            }
        } );

        if ( strtolower( $atts['order'] ) === 'desc' ) {
            $items = array_reverse( $items );
        }

        $limit = absint( $atts['limit'] );
        if ( $limit > 0 ) {
            $items = array_slice( $items, 0, $limit );
        }

        return $items;
    }

    /**
     * Path checks shared by render() and render_list().
     *
     * @return string  Error message, or empty string if access is allowed.
     */
    private static function access_error( string $path ): string {
        if ( ! NC_Ajax::is_safe_path( $path ) ) {
            return __( 'Invalid path.', 'wp-nc-bridge' );
        }

        // Never expose the whole Nextcloud account publicly — require an explicit path.
        if ( $path === '' && ! current_user_can( self::CAPABILITY ) ) {
            return __( 'You do not have permission to access this file list.', 'wp-nc-bridge' );
        }

        return '';
    }

    private function enqueue_assets() {
        if ( self::$enqueued ) {
            return;
        }
        self::$enqueued = true;

        wp_enqueue_script(
            'wpnc-list',
            WPNC_PLUGIN_URL . 'assets/js/list.js',
            array(),  // No jQuery dependency — vanilla JS.
            WPNC_VERSION,
            true      // Load in footer.
        );

        wp_localize_script( 'wpnc-list', 'wpncList', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'error'   => __( 'The file list is currently unavailable.', 'wp-nc-bridge' ),
        ) );
    }

    private static function notice( string $message ): string {
        return '<p class="wpnc-noaccess">' . esc_html( $message ) . '</p>';
    }
}
