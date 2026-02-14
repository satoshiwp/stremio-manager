<?php
/**
 * Stremio Manager → Nextcloud Push
 *
 * Bridges Stremio Manager with WP Nextcloud Bridge to push completed
 * torrent files to a Nextcloud server.
 *
 * Design:
 *   - Manual push only (user clicks a button per file).
 *   - Transfer: EngineFS HTTP URL → NC::upload_from_url() → NC WebDAV. No temp file.
 *   - State: wp_option stores successful pushes; absence = not yet pushed.
 *   - Push log piggybacks on the existing frontend-stats polling — zero extra requests.
 *
 * @package Stremio_Manager
 * @since   2.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SM_NC_Push {

    /** wp_option key for the push log */
    const LOG_KEY = 'sm_nc_push_log';

    /** wp_option key for active (in-progress) pushes */
    const ACTIVE_KEY = 'sm_nc_push_active';

    /** Option-name prefix for per-file push locks (atomic via INSERT IGNORE) */
    const LOCK_PREFIX = 'sm_nc_lock_';

    /** Lock auto-expiry in seconds (safety net for crashed pushes) */
    const LOCK_TTL = 1800;

    /* ================================================================
     *  BOOTSTRAP
     * ============================================================= */

    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_routes' ) );
    }

    /* ================================================================
     *  REST ROUTES
     * ============================================================= */

    public function register_routes() {

        // POST /wp-json/stremio-manager/v1/nc-push
        register_rest_route( 'stremio-manager/v1', '/nc-push', array(
            'methods'             => 'POST',
            'callback'            => array( $this, 'handle_push' ),
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
        ) );

        // DELETE /wp-json/stremio-manager/v1/nc-push?key={hash_idx}
        // Clears a stuck push lock + active state.  If key is omitted, clears ALL.
        register_rest_route( 'stremio-manager/v1', '/nc-push', array(
            'methods'             => 'DELETE',
            'callback'            => array( $this, 'handle_cancel' ),
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
        ) );
    }

    /**
     * Cancel / force-clear a stuck push.
     *
     * @param WP_REST_Request $request  Optional query param: key (hash_idx).
     * @return WP_REST_Response
     */
    public function handle_cancel( WP_REST_Request $request ) {
        $key = sanitize_text_field( $request->get_param( 'key' ) );

        if ( $key ) {
            // Clear one specific push.
            $this->release_lock( $key );
            $this->clear_active( $key );
        } else {
            // Clear ALL active pushes & locks.
            $active = get_option( self::ACTIVE_KEY, array() );
            foreach ( array_keys( $active ) as $k ) {
                $this->release_lock( $k );
            }
            update_option( self::ACTIVE_KEY, array(), false );
        }

        return new WP_REST_Response( array(
            'success' => true,
            'cleared' => $key ?: 'all',
        ), 200 );
    }

    /* ================================================================
     *  PUSH HANDLER
     * ============================================================= */

    /**
     * Handle a single file push request.
     *
     * Expects JSON body: { hash, file_index, file_name }
     *
     * The method is intentionally synchronous — it runs to completion
     * even if the HTTP connection drops (ignore_user_abort).
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public function handle_push( WP_REST_Request $request ) {
        $body = $request->get_json_params();

        $hash       = isset( $body['hash'] )       ? sanitize_text_field( $body['hash'] )       : '';
        $file_index = isset( $body['file_index'] )  ? intval( $body['file_index'] )              : 0;
        $file_name  = isset( $body['file_name'] )   ? sanitize_text_field( $body['file_name'] )  : '';

        // ── Validate input ──────────────────────────────────────
        if ( ! preg_match( '/^[0-9a-fA-F]{40}$/', $hash ) ) {
            return new WP_REST_Response( array(
                'error'   => true,
                'message' => __( 'Invalid info hash.', 'stremio-manager' ),
            ), 400 );
        }
        if ( empty( $file_name ) ) {
            $file_name = $hash . '_' . $file_index;
        }

        $push_key = $hash . '_' . $file_index;

        // ── Already pushed? ─────────────────────────────────────
        $log = get_option( self::LOG_KEY, array() );
        if ( isset( $log[ $push_key ] ) ) {
            return new WP_REST_Response( array(
                'success'     => true,
                'already'     => true,
                'remote_path' => $log[ $push_key ]['path'],
                'message'     => __( 'Already pushed to Nextcloud.', 'stremio-manager' ),
            ), 200 );
        }

        // ── Acquire lock (prevent double push) ──────────────────
        if ( false === $this->acquire_lock( $push_key ) ) {
            return new WP_REST_Response( array(
                'error'   => true,
                'message' => __( 'This file is already being pushed.', 'stremio-manager' ),
            ), 409 );
        }

        // Mark as active so frontend polling can show "pushing" state.
        $this->set_active( $push_key, $file_name );

        // ── Run transfer (long-running) ─────────────────────────
        ignore_user_abort( true );
        set_time_limit( 0 );

        $result = $this->do_transfer( $hash, $file_index, $file_name );

        // ── Clean up ────────────────────────────────────────────
        $this->clear_active( $push_key );
        $this->release_lock( $push_key );

        if ( is_wp_error( $result ) ) {
            return new WP_REST_Response( array(
                'error'   => true,
                'message' => $result->get_error_message(),
            ), 502 );
        }

        return new WP_REST_Response( array(
            'success'     => true,
            'remote_path' => $result['remote_path'],
            'message'     => sprintf(
                __( 'Pushed to Nextcloud: %s', 'stremio-manager' ),
                $result['remote_path']
            ),
        ), 200 );
    }

    /* ================================================================
     *  TRANSFER LOGIC
     * ============================================================= */

    /**
     * EngineFS URL → Nextcloud.  No temp file.
     *
     * NC::upload_from_url() streams directly from the EngineFS HTTP
     * endpoint to Nextcloud WebDAV in 10 MB chunks.  Disk usage: zero.
     *
     * @param string $hash       40-char info hash.
     * @param int    $file_index Zero-based file index.
     * @param string $file_name  Human-readable filename.
     * @return array|WP_Error    { remote_path } on success.
     */
    private function do_transfer( $hash, $file_index, $file_name ) {

        // ── 1. Build EngineFS stream URL ─────────────────────────
        $api = new SM_Stremio_API();
        $url = $api->stream_url( $hash, $file_index );

        // ── 1b. Trigger EngineFS /create to ensure the torrent stream is ready ──
        $create_url = $api->get_base_url() . '/' . rawurlencode( $hash ) . '/create';
        $create_res = wp_remote_get( $create_url, array( 'timeout' => 15, 'sslverify' => false ) );
        if ( is_wp_error( $create_res ) ) {
            error_log( '[SM NC Push] /create failed: ' . $create_res->get_error_message() );
            // Non-fatal: some EngineFS versions don't need /create, continue anyway.
        } else {
            $create_code = wp_remote_retrieve_response_code( $create_res );
            error_log( '[SM NC Push] /create HTTP ' . $create_code . ' for ' . $create_url );
        }

        // ── 2. Stream directly to Nextcloud ──────────────────────
        $nc_client = \WPNC\Nextcloud_Client::from_settings();
        if ( is_wp_error( $nc_client ) ) {
            return $nc_client;
        }

        $options     = get_option( SM_OPTION_KEY, array() );
        $nc_root     = isset( $options['nc_push_path'] ) ? trim( $options['nc_push_path'], '/' ) : 'Stremio';
        $safe_name   = $this->sanitize_filename( $file_name );
        $remote_path = $nc_root . '/' . $safe_name;

        $nc_client->create_folder( $nc_root );

        error_log( '[SM NC Push] Starting upload_from_url: ' . $url . ' → ' . $remote_path );

        $upload = $nc_client->upload_from_url( $url, $remote_path );
        if ( is_wp_error( $upload ) ) {
            error_log( '[SM NC Push] upload_from_url FAILED: ' . $upload->get_error_code() . ' — ' . $upload->get_error_message() );
            return $upload;
        }

        error_log( '[SM NC Push] upload_from_url SUCCESS: ' . $remote_path );

        // ── 3. Record success ────────────────────────────────────
        $push_key = $hash . '_' . $file_index;
        $log      = get_option( self::LOG_KEY, array() );
        $log[ $push_key ] = array(
            'name' => $safe_name,
            'path' => $remote_path,
            'time' => time(),
        );
        update_option( self::LOG_KEY, $log, false );

        return array( 'remote_path' => $remote_path );
    }

    /* ================================================================
     *  PUSH LOG — public accessors for frontend-stats piggyback
     * ============================================================= */

    /**
     * Get the full push log.
     *
     * @return array  { "hash_idx" => { name, path, size, time }, … }
     */
    public static function get_log() {
        return get_option( self::LOG_KEY, array() );
    }

    /**
     * Get the set of currently active (in-progress) pushes.
     *
     * @return array  { "hash_idx" => "file_name", … }
     */
    public static function get_active() {
        return get_option( self::ACTIVE_KEY, array() );
    }

    /* ================================================================
     *  LOCK & ACTIVE STATE
     * ============================================================= */

    /**
     * Acquire an atomic lock for a push key.
     *
     * Uses INSERT IGNORE on wp_options to guarantee atomicity:
     * if two requests race, only one INSERT will succeed.
     * A stale lock older than LOCK_TTL seconds is automatically reclaimed.
     *
     * @param string $key  Push key (hash_idx).
     * @return bool  True if lock acquired, false if already locked.
     */
    private function acquire_lock( $key ) {
        global $wpdb;

        $option_name = self::LOCK_PREFIX . $key;
        $now         = time();

        // Try atomic insert — succeeds only if the row does not exist.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $option_name,
            (string) $now
        ) );

        if ( $inserted ) {
            // Row was created — we hold the lock.
            return true;
        }

        // Row already exists — check if it's a stale lock that should be reclaimed.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $option_name
        ) );

        if ( $existing && ( $now - (int) $existing ) > self::LOCK_TTL ) {
            // Stale lock — attempt atomic reclaim via UPDATE with WHERE condition.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $reclaimed = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                (string) $now,
                $option_name,
                $existing
            ) );
            return $reclaimed > 0;
        }

        // Lock is held by another active push.
        return false;
    }

    /**
     * Release a push lock.
     *
     * @param string $key
     */
    private function release_lock( $key ) {
        delete_option( self::LOCK_PREFIX . $key );
    }

    /**
     * Mark a file as actively being pushed (for frontend status).
     *
     * @param string $key
     * @param string $file_name
     */
    private function set_active( $key, $file_name ) {
        $active = get_option( self::ACTIVE_KEY, array() );
        $active[ $key ] = $file_name;
        update_option( self::ACTIVE_KEY, $active, false );
    }

    /**
     * Remove a file from the active-push set.
     *
     * @param string $key
     */
    private function clear_active( $key ) {
        $active = get_option( self::ACTIVE_KEY, array() );
        unset( $active[ $key ] );
        update_option( self::ACTIVE_KEY, $active, false );
    }

    /* ================================================================
     *  UTILITIES
     * ============================================================= */

    /**
     * Sanitize a filename for safe use on Nextcloud.
     *
     * Strips directory traversal, trims whitespace, replaces risky
     * characters. Preserves Unicode (CJK, Cyrillic, etc.).
     *
     * @param string $name  Raw filename.
     * @return string       Cleaned filename.
     */
    private function sanitize_filename( $name ) {
        // Strip any directory components.
        $name = basename( $name );

        // Remove characters illegal on most filesystems.
        $name = preg_replace( '/[<>:"\/\\\\|?*\x00-\x1F]/', '_', $name );

        // Collapse multiple underscores / dots.
        $name = preg_replace( '/_{2,}/', '_', $name );

        $name = trim( $name, ' ._' );

        // Fallback if empty.
        if ( empty( $name ) ) {
            $name = 'stremio_download_' . time();
        }

        return $name;
    }

    /* ================================================================
     *  AVAILABILITY CHECK
     * ============================================================= */

    /**
     * Check whether the Nextcloud push feature is available:
     *  1. WP Nextcloud Bridge plugin is active.
     *  2. Nextcloud connection is configured.
     *  3. nc_push_enabled option is on.
     *
     * @return bool
     */
    public static function is_available() {
        if ( ! class_exists( 'WPNC\\Nextcloud_Client' ) ) {
            return false;
        }

        $options = get_option( SM_OPTION_KEY, array() );
        if ( empty( $options['nc_push_enabled'] ) || '0' === $options['nc_push_enabled'] ) {
            return false;
        }

        // Verify WPNC has credentials configured.
        $wpnc_opts = get_option( 'wpnc_settings', array() );
        return ! empty( $wpnc_opts['nc_url'] ) && ! empty( $wpnc_opts['nc_username'] ) && ! empty( $wpnc_opts['nc_password'] );
    }
}
