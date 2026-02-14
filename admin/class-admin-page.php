<?php
/**
 * Stremio Manager — WordPress Admin Page
 *
 * Registers a single admin page: Settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SM_Admin_Page {

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_menus' ) );
    }

    /* ─────────────── menu registration ─────────────── */

    public function register_menus() {
        add_menu_page(
            __( 'Stremio Manager', 'stremio-manager' ),
            __( 'Stremio', 'stremio-manager' ),
            'manage_options',
            'stremio-manager',
            array( $this, 'render_settings' ),
            'dashicons-video-alt3',
            80
        );
    }

    /* ══════════════════════════════════════════════════
     *  SETTINGS PAGE
     * ══════════════════════════════════════════════════ */

    public function render_settings() {

        if ( isset( $_POST['sm_settings_nonce'] ) && wp_verify_nonce( $_POST['sm_settings_nonce'], 'sm_save_settings' ) ) {
            $raw_host   = sanitize_text_field( wp_unslash( $_POST['server_host'] ?? '' ) );
            $host_check = sm_validate_server_host( $raw_host );

            if ( is_wp_error( $host_check ) ) {
                echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( $host_check->get_error_message() ) . '</p></div>';
            } else {
                $options = array(
                    'server_host'      => $raw_host,
                    'server_port'      => sanitize_text_field( wp_unslash( $_POST['server_port']  ?? '' ) ),
                    'stremio_web_port' => sanitize_text_field( wp_unslash( $_POST['stremio_web_port'] ?? '' ) ),
                    'poll_interval'    => intval( $_POST['poll_interval'] ?? 5 ),
                    'enable_iina'      => isset( $_POST['enable_iina'] ) ? '1' : '0',
                    'frontend_access'  => sanitize_text_field( wp_unslash( $_POST['frontend_access'] ?? 'logged_in' ) ),
                    'nc_push_enabled'  => isset( $_POST['nc_push_enabled'] ) ? '1' : '0',
                    'nc_push_path'     => sanitize_text_field( wp_unslash( $_POST['nc_push_path'] ?? '/Stremio' ) ),
                );
                update_option( SM_OPTION_KEY, $options );
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'stremio-manager' ) . '</p></div>';
            }
        }

        $opts = get_option( SM_OPTION_KEY, array() );
        ?>
        <div class="wrap">
            <h1>
                <span class="dashicons dashicons-admin-generic" style="font-size:28px;margin-right:6px;vertical-align:middle;"></span>
                <?php esc_html_e( 'Stremio Manager Settings', 'stremio-manager' ); ?>
            </h1>

            <form method="post" style="max-width:650px;">
                <?php wp_nonce_field( 'sm_save_settings', 'sm_settings_nonce' ); ?>

                <!-- ─── Server ─── -->
                <h2 class="title"><?php esc_html_e( 'Server', 'stremio-manager' ); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="server_host"><?php esc_html_e( 'Stremio Server Host', 'stremio-manager' ); ?></label></th>
                        <td>
                            <input type="text" id="server_host" name="server_host" class="regular-text"
                                   value="<?php echo esc_attr( $opts['server_host'] ?? '127.0.0.1' ); ?>" placeholder="127.0.0.1" />
                            <p class="description"><?php esc_html_e( 'IP or hostname of the Stremio Docker container (EngineFS).', 'stremio-manager' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="server_port"><?php esc_html_e( 'EngineFS Port', 'stremio-manager' ); ?></label></th>
                        <td>
                            <input type="number" id="server_port" name="server_port" class="small-text"
                                   value="<?php echo esc_attr( $opts['server_port'] ?? '11470' ); ?>" min="1" max="65535" />
                            <p class="description"><?php esc_html_e( 'Default: 11470. Ensure this port is exposed in docker-compose.yml.', 'stremio-manager' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="stremio_web_port"><?php esc_html_e( 'Stremio Web Port', 'stremio-manager' ); ?></label></th>
                        <td>
                            <input type="number" id="stremio_web_port" name="stremio_web_port" class="small-text"
                                   value="<?php echo esc_attr( $opts['stremio_web_port'] ?? '9080' ); ?>" min="1" max="65535" />
                            <p class="description"><?php esc_html_e( 'Stremio Web UI port for browsing & selecting content. Default: 9080.', 'stremio-manager' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="poll_interval"><?php esc_html_e( 'Poll Interval (sec)', 'stremio-manager' ); ?></label></th>
                        <td>
                            <input type="number" id="poll_interval" name="poll_interval" class="small-text"
                                   value="<?php echo esc_attr( $opts['poll_interval'] ?? 5 ); ?>" min="1" max="60" />
                        </td>
                    </tr>
                </table>

                <!-- ─── Players ─── -->
                <h2 class="title"><?php esc_html_e( 'Players', 'stremio-manager' ); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e( 'VLC', 'stremio-manager' ); ?></th>
                        <td>
                            <p><?php esc_html_e( 'The ▶ VLC button uses the vlc-stream:// protocol. This requires a one-time handler registration — see the setup guide below.', 'stremio-manager' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'IINA (macOS)', 'stremio-manager' ); ?></th>
                        <td>
                            <label for="enable_iina">
                                <input type="checkbox" id="enable_iina" name="enable_iina" value="1"
                                       <?php checked( ( $opts['enable_iina'] ?? '1' ), '1' ); ?> />
                                <?php esc_html_e( 'Show IINA player buttons (iina://open?url=…)', 'stremio-manager' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'IINA natively registers iina:// on install — works out of the box on macOS.', 'stremio-manager' ); ?></p>
                        </td>
                    </tr>
                </table>

                <!-- ─── Frontend / Shortcode ─── -->
                <h2 class="title"><?php esc_html_e( 'Frontend Shortcode', 'stremio-manager' ); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Shortcode', 'stremio-manager' ); ?></th>
                        <td>
                            <code style="font-size:14px;padding:4px 10px;background:#f0f0f1;border-radius:4px;">[stremio_downloads]</code>
                            <p class="description">
                                <?php esc_html_e( 'Place this shortcode in any page or post to display the download monitor.', 'stremio-manager' ); ?>
                            </p>
                            <p class="description" style="margin-top:6px;">
                                <?php esc_html_e( 'Optional attributes:', 'stremio-manager' ); ?>
                                <code>poll="5"</code>
                                <code>show_vlc="1"</code>
                                <code>show_iina="1"</code>
                                <code>show_copy="1"</code>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="frontend_access"><?php esc_html_e( 'Access Control', 'stremio-manager' ); ?></label></th>
                        <td>
                            <select id="frontend_access" name="frontend_access">
                                <option value="logged_in" <?php selected( ( $opts['frontend_access'] ?? 'logged_in' ), 'logged_in' ); ?>><?php esc_html_e( 'Logged-in users only', 'stremio-manager' ); ?></option>
                                <option value="all" <?php selected( ( $opts['frontend_access'] ?? '' ), 'all' ); ?>><?php esc_html_e( 'All visitors (public)', 'stremio-manager' ); ?></option>
                            </select>
                            <p class="description"><?php esc_html_e( 'Who can see the download monitor on the frontend.', 'stremio-manager' ); ?></p>
                        </td>
                    </tr>
                </table>

                <!-- ─── Nextcloud Integration ─── -->
                <?php
                $wpnc_active     = class_exists( 'WPNC\\Nextcloud_Client' );
                $wpnc_configured = false;
                if ( $wpnc_active ) {
                    $wpnc_opts       = get_option( 'wpnc_settings', array() );
                    $wpnc_configured = ! empty( $wpnc_opts['nc_url'] ) && ! empty( $wpnc_opts['nc_username'] ) && ! empty( $wpnc_opts['nc_password'] );
                }
                ?>
                <h2 class="title">
                    <span class="dashicons dashicons-cloud-upload" style="vertical-align:middle;margin-right:4px;color:#0082c9;"></span>
                    <?php esc_html_e( 'Nextcloud Integration', 'stremio-manager' ); ?>
                </h2>

                <?php if ( ! $wpnc_active ) : ?>
                    <div class="notice notice-warning inline" style="margin:8px 0;">
                        <p>
                            <?php esc_html_e( 'WP Nextcloud Bridge plugin is not active. Install and activate it to enable push-to-Nextcloud.', 'stremio-manager' ); ?>
                        </p>
                    </div>
                <?php elseif ( ! $wpnc_configured ) : ?>
                    <div class="notice notice-warning inline" style="margin:8px 0;">
                        <p>
                            <?php
                            printf(
                                esc_html__( 'WP Nextcloud Bridge is active but not configured. %sConfigure it here%s first.', 'stremio-manager' ),
                                '<a href="' . esc_url( admin_url( 'admin.php?page=wp-nc-bridge' ) ) . '">',
                                '</a>'
                            );
                            ?>
                        </p>
                    </div>
                <?php else : ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><?php esc_html_e( 'Enable Push to NC', 'stremio-manager' ); ?></th>
                            <td>
                                <label for="nc_push_enabled">
                                    <input type="checkbox" id="nc_push_enabled" name="nc_push_enabled" value="1"
                                           <?php checked( ( $opts['nc_push_enabled'] ?? '0' ), '1' ); ?> />
                                    <?php esc_html_e( 'Show ☁️ → NC buttons for each file in the download monitor.', 'stremio-manager' ); ?>
                                </label>
                                <p class="description">
                                    <?php
                                    printf(
                                        esc_html__( 'Connected to: %s', 'stremio-manager' ),
                                        '<code>' . esc_html( $wpnc_opts['nc_url'] ?? '' ) . '</code>'
                                    );
                                    ?>
                                    <span style="color:#46b450;font-weight:600;">✅ <?php esc_html_e( 'Ready', 'stremio-manager' ); ?></span>
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="nc_push_path"><?php esc_html_e( 'Destination Folder', 'stremio-manager' ); ?></label></th>
                            <td>
                                <input type="text" id="nc_push_path" name="nc_push_path" class="regular-text"
                                       value="<?php echo esc_attr( $opts['nc_push_path'] ?? '/Stremio' ); ?>"
                                       placeholder="/Stremio" />
                                <p class="description">
                                    <?php esc_html_e( 'Root folder on Nextcloud where files will be uploaded (created automatically if it does not exist).', 'stremio-manager' ); ?>
                                </p>
                            </td>
                        </tr>
                    </table>
                <?php endif; ?>

                <?php submit_button( __( 'Save Settings', 'stremio-manager' ) ); ?>
            </form>

            <!-- ─── Player Setup Guides ─── -->
            <hr />
            <h2><?php esc_html_e( 'Player Setup Guides', 'stremio-manager' ); ?></h2>

            <style>
            .sm-guide{flex:1;min-width:320px;background:#fff;border:1px solid #e2e4e7;border-radius:6px;padding:18px 24px;font-size:14px;line-height:1.7}
            .sm-guide h3{margin-top:0}
            .sm-guide pre{background:#f0f0f1;padding:10px;border-radius:4px;overflow-x:auto;font-size:12px;position:relative;margin:8px 0}
            .sm-guide pre code{white-space:pre-wrap;word-break:break-all}
            .sm-copy-wrap{position:relative}
            .sm-copy-btn{position:absolute;top:6px;right:6px;padding:3px 10px;font-size:11px;border:1px solid #c3c4c7;border-radius:3px;background:#fff;color:#50575e;cursor:pointer;transition:all .15s;z-index:1}
            .sm-copy-btn:hover{background:#0073aa;color:#fff;border-color:#0073aa}
            </style>

            <div style="display:flex;gap:20px;flex-wrap:wrap;max-width:960px;">

                <!-- VLC macOS guide -->
                <div class="sm-guide">
                    <h3>🎬 VLC — macOS</h3>
                    <p><?php esc_html_e( 'One-time setup: paste the command below into Terminal.', 'stremio-manager' ); ?></p>
                    <div class="sm-copy-wrap">
                        <button type="button" class="sm-copy-btn" data-sm-copy="macos">📋 <?php esc_html_e( 'Copy', 'stremio-manager' ); ?></button>
                        <pre id="sm-cmd-macos"><code>cat &gt; /tmp/install-vlc-handler.sh &lt;&lt; 'ENDSCRIPT'
#!/bin/bash
set -e
mkdir -p ~/.local/bin
cat &gt; ~/.local/bin/vlc-url-handler-mac &lt;&lt; 'SHEOF'
#!/bin/sh
URL="$1"
URL="http${URL#vlc-stream}"
/Applications/VLC.app/Contents/MacOS/VLC "$URL" &amp;
SHEOF
chmod +x ~/.local/bin/vlc-url-handler-mac
cat &gt; /tmp/_vlch.applescript &lt;&lt; 'ASEOF'
on open location theURL
  do shell script "$HOME/.local/bin/vlc-url-handler-mac " &amp; quoted form of theURL
end open location
ASEOF
mkdir -p ~/Applications
osacompile -o ~/Applications/VLCHandler.app /tmp/_vlch.applescript
rm -f /tmp/_vlch.applescript
/usr/libexec/PlistBuddy \
  -c "Add :CFBundleURLTypes array" \
  -c "Add :CFBundleURLTypes:0 dict" \
  -c "Add :CFBundleURLTypes:0:CFBundleURLName string VLC-Stream-Protocol" \
  -c "Add :CFBundleURLTypes:0:CFBundleURLSchemes array" \
  -c "Add :CFBundleURLTypes:0:CFBundleURLSchemes:0 string vlc-stream" \
  ~/Applications/VLCHandler.app/Contents/Info.plist
/System/Library/Frameworks/CoreServices.framework/Frameworks/LaunchServices.framework/Support/lsregister -f ~/Applications/VLCHandler.app
echo "✅ vlc-stream:// protocol registered!"
ENDSCRIPT
bash /tmp/install-vlc-handler.sh</code></pre>
                    </div>
                    <p style="color:#46b450;font-size:13px;font-weight:600;">✅ <?php esc_html_e( 'After running, vlc-stream:// links work in every browser — permanently.', 'stremio-manager' ); ?></p>
                    <p style="color:#72777c;font-size:13px;"><?php esc_html_e( 'Note: First click may show "Allow this site to open VLCHandler?" — click Allow.', 'stremio-manager' ); ?></p>
                    <p style="color:#72777c;font-size:13px;"><?php esc_html_e( 'To uninstall: rm -rf ~/Applications/VLCHandler.app', 'stremio-manager' ); ?></p>
                </div>

                <!-- VLC Linux guide -->
                <div class="sm-guide">
                    <h3>🎬 VLC — Linux</h3>
                    <p><?php esc_html_e( 'One-time setup: paste into Terminal to register vlc-stream:// protocol handler.', 'stremio-manager' ); ?></p>
                    <div class="sm-copy-wrap">
                        <button type="button" class="sm-copy-btn" data-sm-copy="linux">📋 <?php esc_html_e( 'Copy', 'stremio-manager' ); ?></button>
                        <pre id="sm-cmd-linux"><code>cat &gt; /tmp/install-vlc-handler.sh &lt;&lt; 'ENDSCRIPT'
#!/bin/bash
set -e
mkdir -p ~/.local/share/applications ~/.local/bin
cat &gt; ~/.local/bin/vlc-url-handler &lt;&lt; 'SHEOF'
#!/bin/sh
URL="$1"
URL="http${URL#vlc-stream}"
exec vlc "$URL"
SHEOF
chmod +x ~/.local/bin/vlc-url-handler
cat &gt; ~/.local/share/applications/vlc-handler.desktop &lt;&lt; 'DKEOF'
[Desktop Entry]
Type=Application
Name=VLC URL Handler
Exec=$HOME/.local/bin/vlc-url-handler %u
MimeType=x-scheme-handler/vlc-stream;
NoDisplay=true
Terminal=false
DKEOF
sed -i "s|\$HOME|$HOME|g" ~/.local/share/applications/vlc-handler.desktop
xdg-mime default vlc-handler.desktop x-scheme-handler/vlc-stream
update-desktop-database ~/.local/share/applications 2&gt;/dev/null || true
echo "✅ vlc-stream:// protocol registered!"
ENDSCRIPT
bash /tmp/install-vlc-handler.sh</code></pre>
                    </div>
                    <p style="color:#46b450;font-size:13px;font-weight:600;">✅ <?php esc_html_e( 'After running once, vlc-stream:// links work in every browser — permanently.', 'stremio-manager' ); ?></p>
                    <p style="color:#72777c;font-size:13px;"><?php esc_html_e( 'To uninstall: rm ~/.local/share/applications/vlc-handler.desktop ~/.local/bin/vlc-url-handler', 'stremio-manager' ); ?></p>
                </div>

                <!-- IINA guide -->
                <div class="sm-guide">
                    <h3>🍎 IINA — macOS</h3>
                    <p><?php esc_html_e( 'IINA automatically registers iina:// on install — no extra setup needed.', 'stremio-manager' ); ?></p>
                    <p><strong><?php esc_html_e( 'Install:', 'stremio-manager' ); ?></strong></p>
                    <pre><code>brew install --cask iina</code></pre>
                    <p><?php esc_html_e( 'Or download from:', 'stremio-manager' ); ?> <a href="https://iina.io" target="_blank" rel="noopener">iina.io</a></p>
                </div>

            </div>

            <script>
            (function(){
                var copyBtns = document.querySelectorAll('[data-sm-copy]');
                for (var i = 0; i < copyBtns.length; i++) {
                    copyBtns[i].addEventListener('click', function(){
                        var target = this.getAttribute('data-sm-copy');
                        var el = document.getElementById('sm-cmd-' + target);
                        if (!el) return;
                        var text = el.textContent;
                        var btn = this;
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(text).then(function(){
                                btn.textContent = '✅ Copied!';
                                setTimeout(function(){ btn.innerHTML = '📋 <?php echo esc_js( __( 'Copy', 'stremio-manager' ) ); ?>'; }, 1500);
                            });
                        } else {
                            var ta = document.createElement('textarea');
                            ta.value = text; ta.style.cssText = 'position:fixed;left:-9999px';
                            document.body.appendChild(ta); ta.select();
                            try { document.execCommand('copy'); btn.textContent = '✅ Copied!'; setTimeout(function(){ btn.innerHTML = '📋 <?php echo esc_js( __( 'Copy', 'stremio-manager' ) ); ?>'; }, 1500); } catch(e){}
                            document.body.removeChild(ta);
                        }
                    });
                }
            })();
            </script>

            <!-- ─── Connection Test & Debug ─── -->
            <hr />
            <h2><?php esc_html_e( 'Connection Test & Debug', 'stremio-manager' ); ?></h2>
            <p>
                <button type="button" id="sm-test-conn" class="button button-secondary">
                    <?php esc_html_e( 'Test Stremio Connection', 'stremio-manager' ); ?>
                </button>
                <button type="button" id="sm-debug-raw" class="button button-secondary" style="margin-left:8px;">
                    🔍 <?php esc_html_e( 'Debug: Show Raw API', 'stremio-manager' ); ?>
                </button>
                <button type="button" id="sm-debug-enriched" class="button button-secondary" style="margin-left:8px;">
                    🔍 <?php esc_html_e( 'Debug: Show Enriched API', 'stremio-manager' ); ?>
                </button>
                <span id="sm-test-result" style="margin-left:12px;"></span>
            </p>
            <div id="sm-debug-output" style="display:none;margin-top:16px;max-width:960px;">
                <pre style="background:#1d2327;color:#50fa7b;padding:16px;border-radius:6px;overflow-x:auto;font-size:12px;max-height:600px;overflow-y:auto;white-space:pre-wrap;word-break:break-all;"><code id="sm-debug-json"></code></pre>
            </div>
        </div>

        <script>
        (function(){
            var btn = document.getElementById('sm-test-conn');
            var btnRaw = document.getElementById('sm-debug-raw');
            var btnEnriched = document.getElementById('sm-debug-enriched');
            var result = document.getElementById('sm-test-result');
            var debugOutput = document.getElementById('sm-debug-output');
            var debugJson = document.getElementById('sm-debug-json');
            var CFG = <?php
                $config = array(
                    'rest_url' => esc_url_raw( rest_url( 'stremio-manager/v1/' ) ),
                    'nonce'    => wp_create_nonce( 'wp_rest' ),
                );
                echo wp_json_encode( $config );
            ?>;

            function doRequest(endpoint, cb) {
                var xhr = new XMLHttpRequest();
                xhr.open('GET', CFG.rest_url + endpoint);
                xhr.setRequestHeader('X-WP-Nonce', CFG.nonce);
                xhr.timeout = 15000;
                xhr.onload = function(){
                    if (xhr.status >= 200 && xhr.status < 300) {
                        try { cb(null, JSON.parse(xhr.responseText)); }
                        catch(e) { cb('Invalid JSON response'); }
                    } else {
                        try { var err = JSON.parse(xhr.responseText); cb('HTTP ' + xhr.status + ': ' + (err.message || xhr.responseText)); }
                        catch(e) { cb('HTTP ' + xhr.status); }
                    }
                };
                xhr.onerror = function(){ cb('Network error'); };
                xhr.ontimeout = function(){ cb('Timeout (15s)'); };
                xhr.send();
            }

            btn.addEventListener('click', function(){
                btn.disabled = true;
                result.textContent = '⏳ Testing…';
                result.style.color = '#666';
                doRequest('settings', function(err, data) {
                    btn.disabled = false;
                    if (err) { result.textContent = '❌ ' + err; result.style.color = '#dc3232'; return; }
                    if (data.error) { result.textContent = '❌ ' + (data.message || 'Error'); result.style.color = '#dc3232'; return; }
                    result.textContent = '✅ Connected! Server responded with ' + Object.keys(data).length + ' settings.';
                    result.style.color = '#46b450';
                });
            });

            function showDebug(endpoint, label) {
                result.textContent = '⏳ Fetching ' + label + '…';
                result.style.color = '#666';
                doRequest(endpoint, function(err, data) {
                    if (err) { result.textContent = '❌ ' + err; result.style.color = '#dc3232'; debugOutput.style.display = 'none'; return; }
                    result.textContent = '✅ ' + label + ' loaded.';
                    result.style.color = '#46b450';
                    debugJson.textContent = JSON.stringify(data, null, 2);
                    debugOutput.style.display = 'block';
                });
            }

            btnRaw.addEventListener('click', function(){ showDebug('debug-stats', 'Raw EngineFS /stats.json'); });
            btnEnriched.addEventListener('click', function(){ showDebug('debug-enriched', 'Enriched stats'); });
        })();
        </script>
        <?php
    }
}
