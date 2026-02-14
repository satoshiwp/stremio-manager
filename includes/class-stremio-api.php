<?php
/**
 * Stremio EngineFS API Wrapper
 *
 * Communicates with the Stremio server's EngineFS endpoint (default port 11470)
 * to retrieve torrent stats, server settings, and construct stream / VLC / IINA URLs.
 *
 * Key EngineFS endpoints:
 *   GET /stats.json          — active torrent stats (download speed, peers, files …)
 *   GET /settings             — server-side settings (cache size, etc.)
 *   GET /{infoHash}/create    — create / start a torrent stream
 *   GET /{infoHash}/{idx}     — raw HTTP stream for file at index {idx}
 *   GET /{infoHash}/destroy   — destroy engine + clean up resources
 *   GET /removeAll            — remove all active torrent engines
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SM_Stremio_API {

    /** @var string */
    private $base_url;

    /** @var array Plugin options */
    private $options;

    /**
     * Constructor — reads plugin options and builds base URL.
     */
    public function __construct() {
        $this->options  = get_option( SM_OPTION_KEY, array() );
        $host           = isset( $this->options['server_host'] ) ? $this->options['server_host'] : '127.0.0.1';
        $port           = isset( $this->options['server_port'] ) ? $this->options['server_port'] : '11470';
        $this->base_url = 'http://' . $host . ':' . $port;
    }

    /* ───────────────── public helpers ───────────────── */

    /**
     * Return the base URL for the EngineFS server (useful for templates).
     */
    public function get_base_url() {
        return $this->base_url;
    }

    /* ───────────────── API calls ───────────────── */

    /**
     * GET /stats.json — raw response from EngineFS.
     *
     * @return array|WP_Error
     */
    public function get_stats_raw() {
        return $this->request( '/stats.json' );
    }

    /**
     * GET /{infoHash}/stats.json — per-torrent detailed stats.
     *
     * @param string $info_hash
     * @return array|WP_Error
     */
    public function get_torrent_stats( $info_hash ) {
        return $this->request( '/' . rawurlencode( $info_hash ) . '/stats.json' );
    }

    /**
     * Get enriched stats: fetches root /stats.json, then for each torrent
     * that lacks a name/files, supplements with per-torrent stats.
     *
     * Returns normalised map: { infoHash: torrentObj }
     *
     * EngineFS /stats.json may return various formats:
     *   A) { "hash1": {...}, "hash2": {...} }               — hash-keyed
     *   B) { "0": { "infoHash":"hash1", ...}, "1": {...} }  — numeric-keyed
     *   C) [ {"infoHash":"hash1", ...}, ... ]                — array (after json_decode)
     *   D) { "torrents": { ... } }                           — wrapped in "torrents"
     *   E) Single object with "infoHash" field               — single torrent
     *
     * @return array|WP_Error
     */
    public function get_stats() {
        $raw = $this->get_stats_raw();
        if ( is_wp_error( $raw ) ) {
            return $raw;
        }
        if ( ! is_array( $raw ) ) {
            return $raw;
        }

        // Unwrap if needed
        $items = $raw;
        if ( isset( $raw['torrents'] ) && is_array( $raw['torrents'] ) ) {
            $items = $raw['torrents'];
        }

        // Detect single-torrent response: has infoHash at top level
        if ( isset( $items['infoHash'] ) && is_string( $items['infoHash'] ) ) {
            $items = array( $items['infoHash'] => $items );
        }

        $normalised = array();

        foreach ( $items as $key => $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }

            // Determine real infoHash: prefer field inside the object, fall back to key
            $hash = (string) $key;
            if ( ! empty( $entry['infoHash'] ) && is_string( $entry['infoHash'] ) ) {
                $hash = $entry['infoHash'];
            } elseif ( ! empty( $entry['ih'] ) && is_string( $entry['ih'] ) ) {
                $hash = $entry['ih'];
            }

            // Check if name is missing or trivial (empty, numeric, very short)
            $has_name  = ! empty( $entry['name'] ) && is_string( $entry['name'] ) && strlen( $entry['name'] ) > 2;
            $has_files = ! empty( $entry['files'] ) && is_array( $entry['files'] ) && count( $entry['files'] ) > 0;

            // If hash looks like a real 40-char hex and we're missing name/files, fetch per-torrent stats
            if ( preg_match( '/^[0-9a-fA-F]{40}$/', $hash ) && ( ! $has_name || ! $has_files ) ) {
                $detail = $this->get_torrent_stats( $hash );
                if ( ! is_wp_error( $detail ) && is_array( $detail ) ) {
                    // Merge detail into entry (detail fields take precedence for name/files)
                    if ( ! $has_name && ! empty( $detail['name'] ) && is_string( $detail['name'] ) ) {
                        $entry['name'] = $detail['name'];
                    }
                    if ( ! $has_files && ! empty( $detail['files'] ) && is_array( $detail['files'] ) ) {
                        $entry['files'] = $detail['files'];
                    }
                    // Also merge any useful fields we didn't have
                    foreach ( array( 'infoHash', 'downloadSpeed', 'uploadSpeed', 'downloaded', 'uploaded', 'peers', 'swarmSize', 'unchoked', 'swarmConnections', 'queued', 'unique' ) as $f ) {
                        if ( ! isset( $entry[ $f ] ) && isset( $detail[ $f ] ) ) {
                            $entry[ $f ] = $detail[ $f ];
                        }
                    }
                }
            }

            // Fallback: derive name from files[0].path or files[0].name
            if ( empty( $entry['name'] ) || ! is_string( $entry['name'] ) || strlen( $entry['name'] ) <= 2 ) {
                if ( ! empty( $entry['files'] ) && is_array( $entry['files'] ) ) {
                    $first = reset( $entry['files'] );
                    if ( is_array( $first ) ) {
                        $fname = '';
                        if ( ! empty( $first['name'] ) )   $fname = $first['name'];
                        elseif ( ! empty( $first['path'] ) ) $fname = $first['path'];
                        if ( $fname ) {
                            $parts = explode( '/', $fname );
                            $entry['name'] = count( $parts ) > 1 ? $parts[0] : $fname;
                        }
                    }
                }
            }

            $entry['infoHash'] = $hash;
            $normalised[ $hash ] = $entry;
        }

        return $normalised;
    }

    /**
     * GET /settings
     *
     * @return array|WP_Error
     */
    public function get_settings() {
        return $this->request( '/settings' );
    }

    /* ───────────────── torrent management ───────────────── */

    /**
     * Destroy a torrent engine (stop + clean up resources).
     *
     * Tries multiple EngineFS endpoints in order:
     *   1. GET /{hash}/destroy  — primary destroy endpoint
     *   2. GET /{hash}/remove   — alternative removal endpoint
     *
     * EngineFS uses GET (not DELETE) for these endpoints.
     *
     * @param string $info_hash  40-char hex info hash.
     * @return array|WP_Error   { 'results' => [ endpoint => http_code, … ] } on success.
     */
    public function destroy_torrent( $info_hash ) {
        $encoded  = rawurlencode( $info_hash );
        $results  = array();

        // /remove is the reliable endpoint (fast, actually delists from stats).
        // /destroy tends to hang / time out — only try it as a fallback.
        $remove_url = $this->base_url . '/' . $encoded . '/remove';
        $response   = wp_remote_get( $remove_url, array( 'timeout' => 10, 'sslverify' => false ) );

        if ( is_wp_error( $response ) ) {
            error_log( '[SM] destroy/remove FAILED for ' . $info_hash . ': ' . $response->get_error_message() );
            $results['remove'] = 'error: ' . $response->get_error_message();
        } else {
            $code = wp_remote_retrieve_response_code( $response );
            $body = wp_remote_retrieve_body( $response );
            error_log( '[SM] destroy/remove HTTP ' . $code . ' for ' . $remove_url . ' — body: ' . substr( $body, 0, 200 ) );
            $results['remove'] = $code;

            if ( $code === 404 || ( $code >= 200 && $code < 300 ) ) {
                return array( 'results' => $results );
            }
        }

        // Fallback: try /destroy with a short timeout (5s).
        $destroy_url = $this->base_url . '/' . $encoded . '/destroy';
        $response    = wp_remote_get( $destroy_url, array( 'timeout' => 5, 'sslverify' => false ) );

        if ( is_wp_error( $response ) ) {
            error_log( '[SM] destroy/destroy FAILED for ' . $info_hash . ': ' . $response->get_error_message() );
            $results['destroy'] = 'error: ' . $response->get_error_message();
        } else {
            $code = wp_remote_retrieve_response_code( $response );
            $body = wp_remote_retrieve_body( $response );
            error_log( '[SM] destroy/destroy HTTP ' . $code . ' for ' . $destroy_url . ' — body: ' . substr( $body, 0, 200 ) );
            $results['destroy'] = $code;

            if ( $code === 404 || ( $code >= 200 && $code < 300 ) ) {
                return array( 'results' => $results );
            }
        }

        return new WP_Error(
            'sm_destroy_http_error',
            sprintf(
                __( 'EngineFS destroy failed for %s — responses: %s', 'stremio-manager' ),
                $info_hash,
                wp_json_encode( $results )
            )
        );
    }

    /* ───────────────── URL builders ───────────────── */

    /**
     * Build the raw HTTP stream URL for a torrent file.
     *
     * @param string $info_hash  40-char hex info hash.
     * @param int    $file_idx   Zero-based file index inside the torrent.
     * @return string  e.g. http://192.168.1.100:11470/abc123…/0
     */
    public function stream_url( $info_hash, $file_idx = 0 ) {
        return $this->base_url . '/' . rawurlencode( $info_hash ) . '/' . intval( $file_idx );
    }

    /**
     * Build an IINA protocol link (macOS).
     *
     * IINA uses the scheme:  iina://open?url=<encoded_http_url>
     *
     * @param string $info_hash
     * @param int    $file_idx
     * @return string  e.g. iina://open?url=http%3A%2F%2F192.168.1.100%3A11470%2Fabc123…%2F0
     */
    public function iina_url( $info_hash, $file_idx = 0 ) {
        return 'iina://open?url=' . rawurlencode( $this->stream_url( $info_hash, $file_idx ) );
    }

    /* ───────────────── internal ───────────────── */

    /**
     * Fire a GET request to the EngineFS server.
     *
     * @param string $path  e.g. "/stats.json"
     * @return array|WP_Error  Decoded JSON or WP_Error on failure.
     */
    private function request( $path ) {
        $url = $this->base_url . $path;

        $response = wp_remote_get( $url, array(
            'timeout'   => 8,
            'sslverify' => false,
        ));

        if ( is_wp_error( $response ) ) {
            return new WP_Error(
                'sm_connection_error',
                sprintf(
                    __( 'Cannot reach Stremio server at %1$s — %2$s', 'stremio-manager' ),
                    esc_url( $url ),
                    $response->get_error_message()
                )
            );
        }

        $code = wp_remote_retrieve_response_code( $response );
        $body = wp_remote_retrieve_body( $response );

        if ( $code < 200 || $code >= 300 ) {
            return new WP_Error(
                'sm_http_error',
                sprintf(
                    __( 'Stremio server returned HTTP %1$d for %2$s', 'stremio-manager' ),
                    $code,
                    esc_url( $url )
                )
            );
        }

        $data = json_decode( $body, true );

        if ( json_last_error() !== JSON_ERROR_NONE ) {
            return new WP_Error(
                'sm_json_error',
                sprintf(
                    __( 'Invalid JSON from %1$s — %2$s', 'stremio-manager' ),
                    esc_url( $url ),
                    json_last_error_msg()
                )
            );
        }

        return $data;
    }
}
