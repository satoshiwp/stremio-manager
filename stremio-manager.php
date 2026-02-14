<?php
/**
 * Plugin Name: Stremio Manager
 * Plugin URI:  https://github.com/stremio-manager
 * Description: Monitor active Stremio downloads, launch streams in VLC / IINA, and display on the frontend via [stremio_downloads] shortcode.
 * Version:     2.7.0
 * Author:      Stremio Manager
 * License:     GPL-2.0-or-later
 * Text Domain: stremio-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* ───────────────────────── constants ───────────────────────── */
define( 'SM_VERSION',     '2.7.0' );
define( 'SM_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'SM_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );
define( 'SM_OPTION_KEY',  'stremio_manager_options' );

/* ───────────────────────── autoload ───────────────────────── */
require_once SM_PLUGIN_DIR . 'includes/class-stremio-api.php';
require_once SM_PLUGIN_DIR . 'admin/class-admin-page.php';

/* ── Conditionally load Nextcloud push (only when WPNC is active) ── */
add_action( 'plugins_loaded', function () {
    if ( class_exists( 'WPNC\\Nextcloud_Client' ) ) {
        require_once SM_PLUGIN_DIR . 'includes/class-sm-nc-push.php';
        new SM_NC_Push();
    }
}, 20 );  // Priority 20: after WPNC's own plugins_loaded (default 10).

/* ──────────── server_host validation (SSRF prevention) ──────────── */

/**
 * Validate a server_host value to prevent SSRF attacks.
 *
 * Allows: IPv4 addresses, plain hostnames, FQDNs.
 * Blocks: cloud metadata IPs (169.254.x.x, 100.100.100.200),
 *         IPv6 addresses, URLs with scheme/path, and empty input.
 *
 * @param string $host  Raw host value.
 * @return true|WP_Error  True if valid, WP_Error with reason if not.
 */
function sm_validate_server_host( $host ) {
    $host = trim( $host );

    if ( $host === '' ) {
        return new WP_Error( 'sm_empty_host', __( 'Server host cannot be empty.', 'stremio-manager' ) );
    }

    // Reject anything that looks like a URL (contains scheme or path separators).
    if ( preg_match( '#[:/\\\\]#', $host ) ) {
        return new WP_Error( 'sm_invalid_host', __( 'Server host must be a plain hostname or IP (no scheme, port, or path).', 'stremio-manager' ) );
    }

    // Block AWS/cloud metadata endpoints and link-local range.
    if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
        $ip = $host;

        // 169.254.0.0/16 — link-local / AWS EC2 metadata.
        if ( strpos( $ip, '169.254.' ) === 0 ) {
            return new WP_Error( 'sm_blocked_host', __( 'Link-local / metadata IP addresses are not allowed.', 'stremio-manager' ) );
        }

        // 100.100.100.200 — Alibaba Cloud metadata.
        if ( $ip === '100.100.100.200' ) {
            return new WP_Error( 'sm_blocked_host', __( 'Cloud metadata IP addresses are not allowed.', 'stremio-manager' ) );
        }

        // Block IPv6 (unlikely via text input but guard against it).
        if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
            return new WP_Error( 'sm_ipv6_host', __( 'IPv6 addresses are not supported. Use an IPv4 address or hostname.', 'stremio-manager' ) );
        }
    } else {
        // Hostname validation: letters, digits, hyphens, dots (RFC 952/1123).
        if ( ! preg_match( '/^[a-zA-Z0-9]([a-zA-Z0-9\-\.]{0,253}[a-zA-Z0-9])?$/', $host ) ) {
            return new WP_Error( 'sm_invalid_host', __( 'Server host contains invalid characters.', 'stremio-manager' ) );
        }

        // Block metadata hostnames.
        $lower = strtolower( $host );
        $blocked_hosts = array(
            'metadata.google.internal',
            'metadata.google',
            'instance-data',
        );
        foreach ( $blocked_hosts as $blocked ) {
            if ( $lower === $blocked || strpos( $lower, $blocked . '.' ) === 0 ) {
                return new WP_Error( 'sm_blocked_host', __( 'Cloud metadata hostnames are not allowed.', 'stremio-manager' ) );
            }
        }
    }

    return true;
}

/* ───────────────────────── activation ───────────────────────── */
register_activation_hook( __FILE__, function () {
    $defaults = array(
        'server_host'      => '127.0.0.1',
        'server_port'      => '11470',
        'stremio_web_port' => '9080',
        'poll_interval'    => 5,
        'enable_iina'      => '1',
        'frontend_access'  => 'logged_in',   // logged_in | all
        'nc_push_enabled'  => '0',
        'nc_push_path'     => '/Stremio',
    );
    if ( ! get_option( SM_OPTION_KEY ) ) {
        add_option( SM_OPTION_KEY, $defaults );
    }
});

/* ───────────────────────── init ───────────────────────── */
add_action( 'plugins_loaded', function () {
    if ( is_admin() ) {
        new SM_Admin_Page();
    }
});

/* ── VLC redirect: /sm-play/{hash}/{idx}/{filename} → EngineFS ── */
add_action( 'init', function () {
    $path = isset( $_SERVER['REQUEST_URI'] ) ? parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) : '';
    if ( preg_match( '#/sm-play/([0-9a-fA-F]{40})/(\d+)/.+#', $path, $m ) ) {
        $opts = get_option( SM_OPTION_KEY, array() );
        $host = isset( $opts['server_host'] ) ? $opts['server_host'] : '127.0.0.1';
        $port = isset( $opts['server_port'] ) ? $opts['server_port'] : '11470';
        $url  = 'http://' . $host . ':' . $port . '/' . $m[1] . '/' . $m[2];
        header( 'Location: ' . $url, true, 302 );
        exit;
    }
}, 1 );

/* ───────────────────── shortcode ───────────────────── */
add_shortcode( 'stremio_downloads', 'sm_shortcode_downloads' );

/**
 * [stremio_downloads] — renders the download monitor on any page / post.
 *
 * Attributes:
 *   poll="5"          override poll interval (seconds)
 *   show_vlc="1"      show VLC buttons       (default 1)
 *   show_iina="1"     show IINA buttons      (default: follows settings)
 *   show_copy="1"     show Copy URL buttons   (default 1)
 */
function sm_shortcode_downloads( $atts ) {
    $options = get_option( SM_OPTION_KEY, array() );

    // Access control
    $access = isset( $options['frontend_access'] ) ? $options['frontend_access'] : 'logged_in';
    if ( $access === 'logged_in' && ! is_user_logged_in() ) {
        return '<p class="sm-fe-notice">' . esc_html__( 'Please log in to view Stremio downloads.', 'stremio-manager' ) . '</p>';
    }

    $a = shortcode_atts( array(
        'poll'      => isset( $options['poll_interval'] ) ? $options['poll_interval'] : 5,
        'show_vlc'  => '1',
        'show_iina' => isset( $options['enable_iina'] ) ? $options['enable_iina'] : '1',
        'show_copy' => '1',
    ), $atts, 'stremio_downloads' );

    $nc_available = class_exists( 'SM_NC_Push' ) && SM_NC_Push::is_available();

    $config = array(
        'rest_url'         => esc_url_raw( rest_url( 'stremio-manager/v1/' ) ),
        'nonce'            => wp_create_nonce( 'wp_rest' ),
        'poll_interval'    => intval( $a['poll'] ),
        'server_host'      => isset( $options['server_host'] ) ? $options['server_host'] : '127.0.0.1',
        'server_port'      => isset( $options['server_port'] ) ? $options['server_port'] : '11470',
        'stremio_web_port' => isset( $options['stremio_web_port'] ) ? $options['stremio_web_port'] : '9080',
        'site_url'         => site_url(),
        'show_vlc'         => (bool) intval( $a['show_vlc'] ),
        'show_iina'        => (bool) intval( $a['show_iina'] ),
        'show_copy'        => (bool) intval( $a['show_copy'] ),
        'nc_push'          => $nc_available,
    );

    // Unique ID so multiple shortcodes on same page don't collide
    static $instance = 0;
    $instance++;
    $uid = 'sm-fe-' . $instance;

    ob_start();
    ?>
    <!-- Stremio Manager frontend widget -->
    <div class="sm-fe" id="<?php echo esc_attr( $uid ); ?>">
        <div class="sm-fe__header">
            <span class="sm-fe__title"><?php esc_html_e( 'Stremio Downloads', 'stremio-manager' ); ?></span>
            <span class="sm-fe__header-right">
                <a class="sm-fe__btn sm-fe__btn--stremio" data-role="stremio-web" href="#" target="_blank" rel="noopener">🎬 <?php esc_html_e( 'Stremio Web', 'stremio-manager' ); ?></a>
                <span class="sm-fe__badge sm-fe__badge--offline" data-role="badge"><?php esc_html_e( 'Connecting…', 'stremio-manager' ); ?></span>
            </span>
        </div>

        <!-- summary -->
        <div class="sm-fe__summary" data-role="summary" style="display:none;">
            <div class="sm-fe__stat">
                <span class="sm-fe__stat-label"><?php esc_html_e( 'Torrents', 'stremio-manager' ); ?></span>
                <span class="sm-fe__stat-value" data-role="total-torrents">0</span>
            </div>
            <div class="sm-fe__stat">
                <span class="sm-fe__stat-label">↓</span>
                <span class="sm-fe__stat-value" data-role="total-down">0 B/s</span>
            </div>
            <div class="sm-fe__stat">
                <span class="sm-fe__stat-label">↑</span>
                <span class="sm-fe__stat-value" data-role="total-up">0 B/s</span>
            </div>
        </div>

        <!-- torrent list -->
        <div data-role="list"></div>

        <!-- empty -->
        <div class="sm-fe__empty" data-role="empty" style="display:none;">
            <?php esc_html_e( 'No active downloads.', 'stremio-manager' ); ?>
        </div>

        <!-- error -->
        <div class="sm-fe__error" data-role="error" style="display:none;">
            <span data-role="error-msg"></span>
        </div>
    </div>

    <?php sm_frontend_css(); ?>

    <script>
    (function(){
        'use strict';
        var ROOT = document.getElementById('<?php echo esc_js( $uid ); ?>');
        if(!ROOT) return;
        var CFG = <?php echo wp_json_encode( $config ); ?>;

        var q = function(sel){ return ROOT.querySelector('[data-role="'+sel+'"]'); };
        var elBadge   = q('badge'),
            elSummary = q('summary'),
            elList    = q('list'),
            elEmpty   = q('empty'),
            elError   = q('error'),
            elErrMsg  = q('error-msg'),
            elTotalT  = q('total-torrents'),
            elTotalD  = q('total-down'),
            elTotalU  = q('total-up'),
            elStremio = q('stremio-web');

        /* Set Stremio Web link */
        if(elStremio && CFG.stremio_web_port){
            elStremio.href='http://'+CFG.server_host+':'+CFG.stremio_web_port;
        }

        var expandedCards = {};
        var ncPushLog = {};   /* { "hash_idx": { path, time } } — populated from REST response */
        var ncPushing = {};   /* { "hash_idx": true } — locally tracked in-flight pushes */
        var ncActive  = {};   /* { "hash_idx": true } — server-side active pushes */
        var destroyedHashes = {};  /* { hash: timestamp } — hashes we successfully destroyed (hidden from UI) */

        function humanSize(b){if(!b||b===0)return'0 B';var u=['B','KB','MB','GB','TB'];var i=Math.floor(Math.log(b)/Math.log(1024));return(b/Math.pow(1024,i)).toFixed(i>0?1:0)+' '+u[i];}
        function humanSpeed(b){return humanSize(b)+'/s';}
        function streamUrl(h,i){return'http://'+CFG.server_host+':'+CFG.server_port+'/'+h+'/'+(i||0);}
        function vlcUrl(h,i,fname){var name=encodeURIComponent(fname||'stream');var base=CFG.site_url.replace(/^https?/,'vlc-stream');return base+'/sm-play/'+h+'/'+(i||0)+'/'+name;}
        function iinaUrl(h,i){return'iina://open?url='+encodeURIComponent(streamUrl(h,i));}
        function esc(s){var d=document.createElement('div');d.appendChild(document.createTextNode(s));return d.innerHTML;}
        function escA(s){return s.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#39;').replace(/</g,'&lt;').replace(/>/g,'&gt;');}

        /** NC push button state for a given file */
        function ncBtnHtml(hash,idx,fname){
            if(!CFG.nc_push) return '';
            var key=hash+'_'+idx;
            if(ncPushLog[key])  return '<button class="sm-fe__btn sm-fe__btn--nc sm-fe__btn--nc-done" disabled title="'+escA(ncPushLog[key].path||'')+'">✅ NC</button>';
            if(ncPushing[key]) return '<button class="sm-fe__btn sm-fe__btn--nc sm-fe__btn--nc-busy" disabled><span class="sm-nc-spin">⏳</span> Pushing…</button>';
            if(ncActive[key]) return '<button class="sm-fe__btn sm-fe__btn--nc sm-fe__btn--nc-busy" data-nc-cancel="'+escA(key)+'" title="Click to force cancel"><span class="sm-nc-spin">⏳</span> Pushing… ✕</button>';
            return '<button class="sm-fe__btn sm-fe__btn--nc" data-nc-push="'+escA(hash)+'" data-nc-idx="'+idx+'" data-nc-name="'+escA(fname)+'">☁️ → NC</button>';
        }

        /** Fire a push-to-NC request (direct, no confirmation) */
        function ncPush(hash,idx,fname,btn){
            var key=hash+'_'+idx;
            if(ncPushing[key]||ncPushLog[key]) return;
            ncPushing[key]=true;
            btn.disabled=true;
            btn.innerHTML='<span class="sm-nc-spin">⏳</span> Pushing…';
            btn.classList.add('sm-fe__btn--nc-busy');

            var xhr=new XMLHttpRequest();
            xhr.open('POST',CFG.rest_url+'nc-push');
            xhr.setRequestHeader('Content-Type','application/json');
            xhr.setRequestHeader('X-WP-Nonce',CFG.nonce);
            xhr.timeout=0; /* no client-side timeout — large files take time */
            xhr.onload=function(){
                delete ncPushing[key];
                try{var r=JSON.parse(xhr.responseText);}catch(e){
                    console.error('[SM NC] Bad JSON (HTTP '+xhr.status+'): '+xhr.responseText.substring(0,500));
                    btn.textContent='❌ Error';btn.classList.add('sm-fe__btn--nc-fail');btn.disabled=false;return;
                }
                if(r.success){
                    console.log('[SM NC] OK: '+JSON.stringify(r));
                    ncPushLog[key]={path:r.remote_path||'',time:Math.floor(Date.now()/1000)};
                    btn.textContent='✅ NC';
                    btn.classList.remove('sm-fe__btn--nc-busy');
                    btn.classList.add('sm-fe__btn--nc-done');
                    btn.disabled=true;
                }else{
                    var errMsg=r.message||'Push failed (HTTP '+xhr.status+')';
                    console.error('[SM NC] FAIL: '+errMsg);
                    btn.textContent='❌ Retry';
                    btn.classList.remove('sm-fe__btn--nc-busy');
                    btn.classList.add('sm-fe__btn--nc-fail');
                    btn.disabled=false;
                    btn.title=errMsg;
                }
            };
            xhr.onerror=function(){
                console.error('[SM NC] Network error for '+key);
                delete ncPushing[key];
                btn.textContent='❌ Retry';
                btn.classList.remove('sm-fe__btn--nc-busy');
                btn.classList.add('sm-fe__btn--nc-fail');
                btn.disabled=false;
            };
            xhr.send(JSON.stringify({hash:hash,file_index:idx,file_name:fname}));
        }

        /** Force-cancel a stuck push (server-side residual) */
        function ncCancel(key,btn){
            btn.disabled=true;
            btn.textContent='Cancelling…';
            var xhr=new XMLHttpRequest();
            xhr.open('DELETE',CFG.rest_url+'nc-push?key='+encodeURIComponent(key));
            xhr.setRequestHeader('X-WP-Nonce',CFG.nonce);
            xhr.onload=function(){
                delete ncActive[key];
                console.log('[SM NC] Cancelled: '+key);
                /* Next poll cycle will re-render the button as ready */
            };
            xhr.onerror=function(){
                console.error('[SM NC] Cancel failed for '+key);
                btn.disabled=false;
                btn.textContent='⏳ Pushing… ✕';
            };
            xhr.send();
        }

        /** ── Torrent destroy (direct, no confirmation) ────── */
        var destroyingHash = {};  /* { hash: true } — in-flight destroy */

        function destroyTorrent(hash,btn){
            if(destroyingHash[hash]) return;
            destroyingHash[hash]=true;
            btn.disabled=true;
            btn.innerHTML='<span class="sm-nc-spin">⏳</span>';
            btn.classList.add('sm-fe__btn--del-busy');

            console.log('[SM Del] Sending DELETE for hash: '+hash);
            console.log('[SM Del] URL: '+CFG.rest_url+'torrent?hash='+encodeURIComponent(hash));

            var xhr=new XMLHttpRequest();
            xhr.open('DELETE',CFG.rest_url+'torrent?hash='+encodeURIComponent(hash));
            xhr.setRequestHeader('X-WP-Nonce',CFG.nonce);
            xhr.onload=function(){
                delete destroyingHash[hash];
                console.log('[SM Del] HTTP '+xhr.status+': '+xhr.responseText.substring(0,500));
                try{var r=JSON.parse(xhr.responseText);}catch(e){
                    console.error('[SM Del] Bad JSON: '+xhr.responseText.substring(0,500));
                    btn.textContent='❌';btn.disabled=false;return;
                }
                if(r.success){
                    console.log('[SM Del] Destroyed: '+hash+' detail: '+JSON.stringify(r.detail||{}));
                    destroyedHashes[hash]=Date.now();
                    var card=btn.closest('.sm-fe__card');
                    if(card){
                        card.style.transition='opacity .4s, max-height .4s';
                        card.style.opacity='0';
                        card.style.maxHeight='0';
                        card.style.overflow='hidden';
                        card.style.padding='0';
                        card.style.margin='0';
                        card.style.borderWidth='0';
                        setTimeout(function(){if(card.parentNode)card.parentNode.removeChild(card);},500);
                    }
                }else{
                    console.error('[SM Del] FAIL: '+(r.message||''));
                    btn.textContent='❌';
                    btn.classList.remove('sm-fe__btn--del-busy');
                    btn.disabled=false;
                    btn.title=r.message||'';
                }
            };
            xhr.onerror=function(){
                console.error('[SM Del] Network error for '+hash);
                delete destroyingHash[hash];
                btn.textContent='❌';
                btn.classList.remove('sm-fe__btn--del-busy');
                btn.disabled=false;
            };
            xhr.send();
        }

        /** Extract the real infoHash from a torrent object (EngineFS uses numeric keys) */
        function realHash(key, t){
            return t.infoHash || t.ih || key;
        }

        /** Derive a human-readable title for a torrent */
        function torrentTitle(t, hash){
            /* 1. torrent-level name */
            if(t.name && String(t.name).length > 2) return t.name;
            /* 2. first file name (strip directory prefix) */
            if(t.files && t.files.length > 0){
                var fn = t.files[0].name || '';
                if(fn){
                    var parts = fn.split('/');
                    return parts[parts.length - 1];
                }
            }
            /* 3. fall back to hash */
            return hash;
        }

        function copyUrl(text,btn){
            if(navigator.clipboard&&navigator.clipboard.writeText){
                navigator.clipboard.writeText(text).then(function(){flashBtn(btn,'✓');});
            }else{
                var ta=document.createElement('textarea');ta.value=text;ta.style.cssText='position:fixed;left:-9999px';
                document.body.appendChild(ta);ta.select();
                try{document.execCommand('copy');flashBtn(btn,'✓');}catch(e){}
                document.body.removeChild(ta);
            }
        }
        function flashBtn(btn,m){var o=btn.textContent;btn.textContent=m;btn.disabled=true;setTimeout(function(){btn.textContent=o;btn.disabled=false;},1000);}

        function renderCard(hash,t){
            var files=t.files||[],totalSize=0;
            files.forEach(function(f){totalSize+=(f.length||0);});
            var dl=t.downloaded||0, pct=totalSize>0?Math.min(100,(dl/totalSize*100)).toFixed(1):0;
            var title=torrentTitle(t, hash);

            var h='<div class="sm-fe__card">';
            h+='<div class="sm-fe__card-header">';
            h+='<div class="sm-fe__card-header-left"><div class="sm-fe__card-name">'+esc(title)+'</div>';
            h+='<div class="sm-fe__card-hash">'+esc(hash)+'</div></div>';
            h+='<button class="sm-fe__btn sm-fe__btn--del" data-destroy="'+escA(hash)+'" title="Delete torrent">🗑️</button>';
            h+='</div>';
            h+='<div class="sm-fe__card-meta">';
            h+='<span>↓ <b>'+humanSpeed(t.downloadSpeed)+'</b></span>';
            h+='<span>↑ <b>'+humanSpeed(t.uploadSpeed)+'</b></span>';
            h+='<span>Peers: <b>'+(t.peers||0)+'/'+(t.swarmSize||0)+'</b></span>';
            h+='<span>'+humanSize(dl)+(totalSize>0?' / '+humanSize(totalSize):'')+'</span>';
            h+='</div>';
            h+='<div class="sm-fe__progress"><div class="sm-fe__progress-bar" style="width:'+pct+'%"></div></div>';

            if(files.length>0){
                var exp=!!expandedCards[hash];
                h+='<div class="sm-fe__files-toggle" data-toggle="'+escA(hash)+'">'+(exp?'▾':'▸')+' Files ('+files.length+')</div>';
                h+='<div class="sm-fe__files" style="display:'+(exp?'block':'none')+'">';
                files.forEach(function(f,idx){
                    var sU=streamUrl(hash,idx);
                    var fname=f.name||('File #'+idx);
                    h+='<div class="sm-fe__file">';
                    h+='<span class="sm-fe__file-name">'+esc(fname)+'</span>';
                    h+='<span class="sm-fe__file-size">'+humanSize(f.length)+'</span>';
                    h+='<span class="sm-fe__file-actions">';
                    if(CFG.show_vlc)  h+='<a class="sm-fe__btn sm-fe__btn--vlc" href="'+escA(vlcUrl(hash,idx,fname))+'">▶ VLC</a>';
                    if(CFG.show_iina) h+='<a class="sm-fe__btn sm-fe__btn--iina" href="'+escA(iinaUrl(hash,idx))+'">▶ IINA</a>';
                    if(CFG.show_copy) h+='<button class="sm-fe__btn sm-fe__btn--copy" data-copy="'+escA(sU)+'">📋</button>';
                    h+=ncBtnHtml(hash,idx,fname);
                    h+='</span></div>';
                });
                h+='</div>';
            } else {
                var sU0=streamUrl(hash,0);
                h+='<div class="sm-fe__card-actions">';
                if(CFG.show_vlc)  h+='<a class="sm-fe__btn sm-fe__btn--vlc" href="'+escA(vlcUrl(hash,0,title))+'">▶ VLC</a>';
                if(CFG.show_iina) h+='<a class="sm-fe__btn sm-fe__btn--iina" href="'+escA(iinaUrl(hash,0))+'">▶ IINA</a>';
                if(CFG.show_copy) h+='<button class="sm-fe__btn sm-fe__btn--copy" data-copy="'+escA(sU0)+'">📋 Copy URL</button>';
                h+=ncBtnHtml(hash,0,title);
                h+='</div>';
            }

            h+='</div>';
            return h;
        }

        /**
         * Parse EngineFS stats into a normalised { infoHash: torrentObj } map.
         * EngineFS may return:
         *   A) { "0": {infoHash:"abc",…}, "1": {…} }    — numeric keys
         *   B) { "abc...": {…}, "def...": {…} }          — hash keys
         *   C) { torrents: { ... } }                       — wrapped
         *   D) [ {infoHash:"abc",…}, … ]                  — array
         */
        function parseTorrents(data){
            var out={};
            if(!data||typeof data!=='object') return out;
            var src=data;
            if(data.torrents&&typeof data.torrents==='object') src=data.torrents;
            if(Array.isArray(src)){
                src.forEach(function(t){var k=t.infoHash||t.ih||'';if(k)out[k]=t;});
            } else {
                Object.keys(src).forEach(function(k){
                    var t=src[k];
                    if(typeof t==='object'&&t!==null){
                        var hash=realHash(k,t);
                        out[hash]=t;
                    }
                });
            }
            return out;
        }

        function renderStats(data){
            /* Extract NC push metadata before parsing torrents */
            if(data && data.__nc_push_log){
                ncPushLog=data.__nc_push_log;
                delete data.__nc_push_log;
            }
            if(data && data.__nc_push_active){
                ncActive=data.__nc_push_active;
                delete data.__nc_push_active;
            }
            /* (DOM is about to be replaced) */
            var torrents=parseTorrents(data);
            /* Filter out hashes we've already destroyed (client-side hide) */
            var keys=Object.keys(torrents).filter(function(k){
                if(destroyedHashes[k]){
                    /* If it's been >5 minutes, maybe EngineFS genuinely re-added it — show again */
                    if(Date.now()-destroyedHashes[k]>300000){ delete destroyedHashes[k]; return true; }
                    return false;
                }
                return true;
            });
            var cnt=keys.length;

            elError.style.display='none';
            elBadge.className='sm-fe__badge sm-fe__badge--online';
            elBadge.textContent='Online';

            if(cnt===0){elList.innerHTML='';elEmpty.style.display='block';elSummary.style.display='none';return;}

            elEmpty.style.display='none';
            elSummary.style.display='flex';
            var tD=0,tU=0;
            keys.forEach(function(k){tD+=(torrents[k].downloadSpeed||0);tU+=(torrents[k].uploadSpeed||0);});
            elTotalT.textContent=cnt;
            elTotalD.textContent=humanSpeed(tD);
            elTotalU.textContent=humanSpeed(tU);

            var html='';
            keys.forEach(function(k){html+=renderCard(k,torrents[k]);});
            elList.innerHTML=html;
            bindEvents();
        }

        function showError(msg){
            elList.innerHTML='';elEmpty.style.display='none';elSummary.style.display='none';
            elError.style.display='block';elErrMsg.textContent=msg;
            elBadge.className='sm-fe__badge sm-fe__badge--offline';elBadge.textContent='Offline';
        }

        function bindEvents(){
            var togs=ROOT.querySelectorAll('[data-toggle]');
            for(var i=0;i<togs.length;i++){
                togs[i].addEventListener('click',function(){
                    var hash=this.getAttribute('data-toggle'),list=this.nextElementSibling;
                    if(!list)return;
                    var showing=list.style.display!=='none';
                    list.style.display=showing?'none':'block';
                    this.textContent=(showing?'▸':'▾')+this.textContent.substring(1);
                    expandedCards[hash]=!showing;
                });
            }
            var cbs=ROOT.querySelectorAll('[data-copy]');
            for(var j=0;j<cbs.length;j++){
                cbs[j].addEventListener('click',function(){copyUrl(this.getAttribute('data-copy'),this);});
            }
            /* NC push buttons — click to push directly */
            var ncs=ROOT.querySelectorAll('[data-nc-push]');
            for(var k=0;k<ncs.length;k++){
                ncs[k].addEventListener('click',function(){
                    ncPush(this.getAttribute('data-nc-push'),parseInt(this.getAttribute('data-nc-idx'),10),this.getAttribute('data-nc-name'),this);
                });
            }
            /* NC cancel buttons — click to force-clear stuck server-side state */
            var cancels=ROOT.querySelectorAll('[data-nc-cancel]');
            for(var c=0;c<cancels.length;c++){
                cancels[c].addEventListener('click',function(){
                    ncCancel(this.getAttribute('data-nc-cancel'),this);
                });
            }
            /* Destroy torrent buttons — click to destroy directly */
            var dels=ROOT.querySelectorAll('[data-destroy]');
            for(var d=0;d<dels.length;d++){
                dels[d].addEventListener('click',function(){
                    destroyTorrent(this.getAttribute('data-destroy'),this);
                });
            }
        }

        function poll(){
            var xhr=new XMLHttpRequest();
            xhr.open('GET',CFG.rest_url+'frontend-stats');
            xhr.setRequestHeader('X-WP-Nonce',CFG.nonce);
            xhr.timeout=10000;
            xhr.onload=function(){
                if(xhr.status>=200&&xhr.status<300){
                    try{
                        var d=JSON.parse(xhr.responseText);
                        console.log('[SM] frontend-stats response:', JSON.stringify(d).substring(0,2000));
                        if(d.error)showError(d.message||'Error');else renderStats(d);
                    }
                    catch(e){showError('Invalid JSON');}
                }else{showError('HTTP '+xhr.status);}
            };
            xhr.onerror=function(){showError('Network error');};
            xhr.ontimeout=function(){showError('Timeout');};
            xhr.send();
        }

        poll();
        setInterval(poll, CFG.poll_interval*1000);
    })();
    </script>
    <?php

    return ob_get_clean();
}

/**
 * Print frontend CSS (only once per page, even with multiple shortcodes).
 */
function sm_frontend_css() {
    static $printed = false;
    if ( $printed ) {
        return;
    }
    $printed = true;
    ?>
    <style>
    /* ── Stremio Manager — frontend widget ── */
    .sm-fe{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Oxygen-Sans,Ubuntu,Cantarell,sans-serif;max-width:780px;margin:20px auto;border:1px solid #ddd;border-radius:10px;overflow:hidden;background:#fff;color:#1d2327;font-size:14px;line-height:1.5}
    .sm-fe__header{display:flex;align-items:center;justify-content:space-between;padding:14px 20px;background:#f8f9fa;border-bottom:1px solid #eee}
    .sm-fe__title{font-size:17px;font-weight:700}
    .sm-fe__header-right{display:flex;align-items:center;gap:10px}
    .sm-fe__badge{padding:2px 10px;border-radius:12px;font-size:11px;font-weight:600}
    .sm-fe__badge--online{background:#e6f4ea;color:#1e7e34}
    .sm-fe__badge--offline{background:#fdecea;color:#b71c1c}

    .sm-fe__summary{display:flex;gap:16px;padding:12px 20px;background:#fafbfc;border-bottom:1px solid #eee}
    .sm-fe__stat{display:flex;align-items:center;gap:6px}
    .sm-fe__stat-label{font-size:12px;color:#72777c;text-transform:uppercase;letter-spacing:.3px}
    .sm-fe__stat-value{font-size:16px;font-weight:700}

    .sm-fe__card{padding:16px 20px;border-bottom:1px solid #f0f0f1}
    .sm-fe__card:last-child{border-bottom:0}
    .sm-fe__card-name{font-size:15px;font-weight:600;word-break:break-all}
    .sm-fe__card-hash{font-size:11px;color:#999;font-family:monospace;margin-top:2px}
    .sm-fe__card-meta{display:flex;gap:14px;flex-wrap:wrap;margin-top:8px;font-size:13px;color:#50575e}
    .sm-fe__card-meta b{color:#1d2327}
    .sm-fe__card-actions{display:flex;gap:8px;margin-top:10px}

    .sm-fe__progress{height:5px;background:#e9ecef;border-radius:3px;margin-top:8px;overflow:hidden}
    .sm-fe__progress-bar{height:100%;background:linear-gradient(90deg,#0073aa,#00a0d2);border-radius:3px;transition:width .4s}

    .sm-fe__files-toggle{font-size:12px;font-weight:600;text-transform:uppercase;color:#72777c;letter-spacing:.4px;margin-top:10px;cursor:pointer;user-select:none}
    .sm-fe__files-toggle:hover{color:#0073aa}
    .sm-fe__file{display:flex;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid #f7f7f7;font-size:13px}
    .sm-fe__file:last-child{border-bottom:0}
    .sm-fe__file-name{flex:1;word-break:break-all}
    .sm-fe__file-size{color:#72777c;white-space:nowrap}
    .sm-fe__file-actions{display:flex;gap:5px;flex-shrink:0}

    .sm-fe__btn{display:inline-flex;align-items:center;gap:3px;padding:3px 10px;border:1px solid #d4d4d4;border-radius:4px;font-size:12px;font-weight:500;cursor:pointer;text-decoration:none;background:#fff;color:#1d2327;transition:all .15s;line-height:1.5}
    .sm-fe__btn:hover{background:#f0f0f1;border-color:#0073aa;color:#0073aa}
    .sm-fe__btn--vlc{background:#ff8c00;color:#fff;border-color:#ff8c00}
    .sm-fe__btn--vlc:hover{background:#e67e00;color:#fff}
    .sm-fe__btn--iina{background:#1e1e2e;color:#a6e3a1;border-color:#1e1e2e}
    .sm-fe__btn--iina:hover{background:#313244;color:#a6e3a1}
    .sm-fe__btn--copy{background:#0073aa;color:#fff;border-color:#0073aa}
    .sm-fe__btn--copy:hover{background:#006291;color:#fff}
    .sm-fe__btn--stremio{background:#7b5bf5;color:#fff;border-color:#7b5bf5;font-size:13px;padding:5px 14px;font-weight:600}
    .sm-fe__btn--stremio:hover{background:#6a4de0;color:#fff;border-color:#5a3dcf}

    .sm-fe__btn--nc{background:#0082c9;color:#fff;border-color:#0082c9}
    .sm-fe__btn--nc:hover{background:#006ba1;color:#fff;border-color:#005a8a}
    .sm-fe__btn--nc-done{background:#e6f4ea;color:#1e7e34;border-color:#c3e6cb;cursor:default}
    .sm-fe__btn--nc-busy{background:#fff3cd;color:#856404;border-color:#ffc107;cursor:wait}
    .sm-fe__btn--nc-fail{background:#fdecea;color:#b71c1c;border-color:#f5c6cb}
    .sm-fe__btn--nc-fail:hover{background:#f8d7da;border-color:#dc3232;color:#b71c1c}
    .sm-fe__card-header{display:flex;align-items:flex-start;justify-content:space-between;gap:8px}
    .sm-fe__card-header-left{flex:1;min-width:0}
    .sm-fe__btn--del{background:transparent;color:#999;border:1px solid transparent;padding:2px 6px;font-size:16px;line-height:1;cursor:pointer;flex-shrink:0;border-radius:4px;transition:all .2s}
    .sm-fe__btn--del:hover{background:#fdecea;color:#dc3232;border-color:#f5c6cb}
    .sm-fe__btn--del-busy{color:#856404;cursor:wait}
    @keyframes sm-spin{from{transform:rotate(0deg)}to{transform:rotate(360deg)}}
    .sm-nc-spin{display:inline-block;animation:sm-spin 1s linear infinite}

    .sm-fe__empty,.sm-fe__error{text-align:center;padding:40px 20px;color:#72777c}
    .sm-fe__error{color:#dc3232}
    .sm-fe-notice{padding:12px 16px;background:#fef3cd;border:1px solid #ffc107;border-radius:6px;color:#856404;font-size:14px}

    /* ── dark mode ── */
    @media(prefers-color-scheme:dark){
        .sm-fe{background:#1e1e2e;color:#cdd6f4;border-color:#45475a}
        .sm-fe__header{background:#181825;border-color:#313244}
        .sm-fe__summary{background:#181825;border-color:#313244}
        .sm-fe__stat-value,.sm-fe__card-meta b{color:#cdd6f4}
        .sm-fe__card{border-color:#313244}
        .sm-fe__card-name{color:#cdd6f4}
        .sm-fe__progress{background:#313244}
        .sm-fe__file{border-color:#313244}
        .sm-fe__btn{background:#313244;color:#cdd6f4;border-color:#45475a}
        .sm-fe__btn:hover{background:#45475a;border-color:#89b4fa;color:#89b4fa}
        .sm-fe__btn--vlc{background:#ff8c00;color:#fff;border-color:#ff8c00}
        .sm-fe__btn--iina{background:#1e1e2e;color:#a6e3a1;border-color:#45475a}
        .sm-fe__btn--copy{background:#89b4fa;color:#1e1e2e;border-color:#89b4fa}
        .sm-fe__btn--stremio{background:#9b7bff;color:#fff;border-color:#9b7bff}
        .sm-fe__btn--stremio:hover{background:#b49bff;color:#fff;border-color:#b49bff}
        .sm-fe__btn--nc{background:#0082c9;color:#fff;border-color:#0082c9}
        .sm-fe__btn--nc:hover{background:#009de0;color:#fff;border-color:#009de0}
        .sm-fe__btn--nc-done{background:#1e3a2a;color:#a6e3a1;border-color:#2d5a3d;cursor:default}
        .sm-fe__btn--nc-busy{background:#3a351e;color:#f9e2af;border-color:#5a5030;cursor:wait}
        .sm-fe__btn--nc-fail{background:#3a1e1e;color:#f38ba8;border-color:#5a2d2d}
        .sm-fe__btn--nc-fail:hover{background:#4a2a2a;border-color:#f38ba8;color:#f38ba8}
        .sm-fe__btn--del{color:#6c7086}
        .sm-fe__btn--del:hover{background:#3a1e1e;color:#f38ba8;border-color:#5a2d2d}
        .sm-fe__btn--del-busy{color:#f9e2af}
        .sm-fe__empty{color:#6c7086}
        .sm-fe__badge--online{background:#1e3a2a;color:#a6e3a1}
        .sm-fe__badge--offline{background:#3a1e1e;color:#f38ba8}
    }
    </style>
    <?php
}

/* ───────────── REST API (internal AJAX bridge) ────────────── */
add_action( 'rest_api_init', function () {

    /* GET /wp-json/stremio-manager/v1/settings — admin only */
    register_rest_route( 'stremio-manager/v1', '/settings', array(
        'methods'             => 'GET',
        'callback'            => 'sm_rest_settings',
        'permission_callback' => 'sm_permission_admin',
    ));

    /* POST /wp-json/stremio-manager/v1/options — admin only */
    register_rest_route( 'stremio-manager/v1', '/options', array(
        'methods'             => 'POST',
        'callback'            => 'sm_rest_save_options',
        'permission_callback' => 'sm_permission_admin',
    ));

    /* GET /wp-json/stremio-manager/v1/frontend-stats — for shortcode */
    register_rest_route( 'stremio-manager/v1', '/frontend-stats', array(
        'methods'             => 'GET',
        'callback'            => 'sm_rest_stats',
        'permission_callback' => 'sm_permission_frontend',
    ));

    /* DELETE /wp-json/stremio-manager/v1/torrent?hash={infoHash} — destroy a torrent */
    register_rest_route( 'stremio-manager/v1', '/torrent', array(
        'methods'             => 'DELETE',
        'callback'            => 'sm_rest_destroy_torrent',
        'permission_callback' => 'sm_permission_frontend',
    ));

    /* GET /wp-json/stremio-manager/v1/debug-stats — raw EngineFS response for debugging */
    register_rest_route( 'stremio-manager/v1', '/debug-stats', array(
        'methods'             => 'GET',
        'callback'            => 'sm_rest_debug_stats',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ));

    /* GET /wp-json/stremio-manager/v1/debug-enriched — enriched stats for debugging */
    register_rest_route( 'stremio-manager/v1', '/debug-enriched', array(
        'methods'             => 'GET',
        'callback'            => 'sm_rest_debug_enriched',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ));

});

/** Admin permission check */
function sm_permission_admin() {
    return current_user_can( 'manage_options' );
}

/** Frontend permission check — respects the frontend_access option */
function sm_permission_frontend() {
    $options = get_option( SM_OPTION_KEY, array() );
    $access  = isset( $options['frontend_access'] ) ? $options['frontend_access'] : 'logged_in';

    if ( $access === 'all' ) {
        return true;
    }
    return is_user_logged_in();
}

/**
 * Debug: return raw EngineFS /stats.json without processing
 */
function sm_rest_debug_stats( WP_REST_Request $request ) {
    $api = new SM_Stremio_API();
    $raw = $api->get_stats_raw();

    if ( is_wp_error( $raw ) ) {
        return new WP_REST_Response( array(
            'error'   => true,
            'message' => $raw->get_error_message(),
        ), 502 );
    }
    return new WP_REST_Response( array(
        'raw_type'     => gettype( $raw ),
        'raw_keys'     => is_array( $raw ) ? array_keys( $raw ) : null,
        'raw_response' => $raw,
    ), 200 );
}

/**
 * Debug: return enriched stats (same as frontend-stats but with extra debug info)
 */
function sm_rest_debug_enriched( WP_REST_Request $request ) {
    $api   = new SM_Stremio_API();
    $stats = $api->get_stats();

    if ( is_wp_error( $stats ) ) {
        return new WP_REST_Response( array(
            'error'   => true,
            'message' => $stats->get_error_message(),
        ), 502 );
    }
    return new WP_REST_Response( array(
        'enriched_keys' => is_array( $stats ) ? array_keys( $stats ) : null,
        'enriched_data' => $stats,
    ), 200 );
}

/**
 * Proxy Stremio EngineFS /stats.json (enriched with per-torrent details).
 *
 * When Nextcloud push is available, the response is augmented with:
 *   __nc_push_log    — successfully pushed files.
 *   __nc_push_active — files currently being pushed.
 * The frontend strips these before parsing torrent data.
 */
function sm_rest_stats( WP_REST_Request $request ) {
    $api   = new SM_Stremio_API();
    $stats = $api->get_stats();

    if ( is_wp_error( $stats ) ) {
        return new WP_REST_Response( array(
            'error'   => true,
            'message' => $stats->get_error_message(),
        ), 502 );
    }

    // Piggyback NC push state onto the response (zero extra HTTP requests).
    if ( class_exists( 'SM_NC_Push' ) && SM_NC_Push::is_available() ) {
        $stats['__nc_push_log']    = SM_NC_Push::get_log();
        $stats['__nc_push_active'] = SM_NC_Push::get_active();
    }

    return new WP_REST_Response( $stats, 200 );
}

/**
 * Proxy Stremio EngineFS /settings
 */
function sm_rest_settings( WP_REST_Request $request ) {
    $api      = new SM_Stremio_API();
    $settings = $api->get_settings();

    if ( is_wp_error( $settings ) ) {
        return new WP_REST_Response( array(
            'error'   => true,
            'message' => $settings->get_error_message(),
        ), 502 );
    }
    return new WP_REST_Response( $settings, 200 );
}

/**
 * Destroy a torrent via EngineFS.
 */
function sm_rest_destroy_torrent( WP_REST_Request $request ) {
    $hash = sanitize_text_field( $request->get_param( 'hash' ) );

    if ( ! preg_match( '/^[0-9a-fA-F]{40}$/', $hash ) ) {
        return new WP_REST_Response( array(
            'error'   => true,
            'message' => __( 'Invalid info hash.', 'stremio-manager' ),
        ), 400 );
    }

    $api    = new SM_Stremio_API();
    $result = $api->destroy_torrent( $hash );

    if ( is_wp_error( $result ) ) {
        return new WP_REST_Response( array(
            'error'   => true,
            'message' => $result->get_error_message(),
        ), 502 );
    }

    return new WP_REST_Response( array(
        'success' => true,
        'hash'    => $hash,
        'detail'  => isset( $result['results'] ) ? $result['results'] : null,
        'message' => sprintf( __( 'Torrent %s destroyed.', 'stremio-manager' ), substr( $hash, 0, 8 ) . '…' ),
    ), 200 );
}

/**
 * Save plugin options via REST
 */
function sm_rest_save_options( WP_REST_Request $request ) {
    $body = $request->get_json_params();

    // Validate server_host before saving (SSRF prevention).
    if ( isset( $body['server_host'] ) ) {
        $host_check = sm_validate_server_host( $body['server_host'] );
        if ( is_wp_error( $host_check ) ) {
            return new WP_REST_Response( array(
                'error'   => true,
                'message' => $host_check->get_error_message(),
            ), 400 );
        }
    }

    $allowed = array( 'server_host', 'server_port', 'stremio_web_port', 'poll_interval', 'enable_iina', 'frontend_access', 'nc_push_enabled', 'nc_push_path' );
    $options = get_option( SM_OPTION_KEY, array() );

    foreach ( $allowed as $key ) {
        if ( isset( $body[ $key ] ) ) {
            $options[ $key ] = sanitize_text_field( $body[ $key ] );
        }
    }

    update_option( SM_OPTION_KEY, $options );

    return new WP_REST_Response( array( 'success' => true, 'options' => $options ), 200 );
}

