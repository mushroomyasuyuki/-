<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * カーペットの注文（公開の「新ページ」→ 管理者だけの「特許ページ」→ お客様の選択 → PAY.JP 決済）
 *
 * - 新ページ [cfp_carpet_order]：カーペットだけ。画像・仕様・サイズ・お客様情報を入れて「発注」。色変換はお客様に見せない。
 *   発注すると、お客様へ受付メール、管理者へ通知メール（特許ページで開くリンク付き）、工場へ納期確認メール（元画像を添付）。
 * - 特許ページ（[wallpaper_carpet_simulator]・管理者だけ）：?cfp_order=番号 で開くと注文の画像と仕様を読み込んで3通りに変換し、
 *   「お客様へプレビューを送る」でプレビュー画像を添付したメールを送る（assets/js/carpet-order-admin.js）。
 * - お客様はメールのリンク（新ページ ?cfp_co=番号&t=鍵）で案を選ぶ（どれも不可ならコメントを添えて送る → 管理者へ通知）。
 *   案を選ぶと金額が決まり、そのページで PAY.JP（カード・3Dセキュア）で決済する。決済が済むと正式発注として
 *   お客様・管理者・工場へメールを送る。
 * - 金額はサーバーで計算する（画面の値は使わない）。PAY.JP の秘密鍵はサーバーにだけ保存し、ページには出さない。
 */
class CFP_Carpet_Order {

    const POST_TYPE = 'cfp_carpet_order';
    const SHORTCODE = 'cfp_carpet_order';
    const DIR = 'cfp-orders-private';
    const OPT = 'cfp_co_settings';
    const META = '_cfp_co';
    const MAX_UPLOAD = 30 * 1024 * 1024;
    const MAX_SOURCE = 100 * 1024 * 1024; // 入稿データ（PSD・AI）の元のファイルの上限
    const RATE_PER_HOUR = 10;
    const TAX_RATE = 0.10;
    const PRICE_PER_COLOR = 10000; // オプションカラー（OP-xx）1色の値段（税別）
    const PRICE_CUSTOM_COLOR = 35000; // パレットにない特注カラー1色の値段（税別）
    const FREE_OP = ['OP-03', 'OP-05']; // オプション色のうち無料の色
    // HPの初期（旧パレット）の色。特許ページの FREE_PALETTE・OP_PALETTE_RAW と同じ
    /** The name of a preview case (A案／B案／C案…). A case whose colours were chosen by hand gets its own name. */
    private static function vlabel($o, $k) {
        return $o['previews'][$k]['label'] ?? (self::VARIANTS[$k] ?? $k);
    }

    /** 1回のご注文の上限：面積（㎡）と1辺の長さ（mm）。これより大きいものはお問い合わせで受ける（実寸PSDを作れる大きさ）. */
    const MAX_AREA = 50;
    const MAX_SIDE = 20000;

    /** 決済後のダウンロードリンク（元データ・変換後データ・PSD）の有効日数. */
    const DL_DAYS = 90;

    /** 納期の目安（プレビューを送るときに変えられる）. */
    const LEAD_DEFAULT = '約20営業日';

    const PALETTE_FREE = [
        ['基本-01', '#EFEFEF'],
        ['基本-02', '#E8AB82'],
        ['基本-03', '#DB9514'],
        ['基本-04', '#898989'],
        ['基本-05', '#95B7E1'],
        ['基本-06', '#C8161E'],
        ['基本-07', '#DC5310'],
        ['基本-08', '#FABE00'],
        ['基本-09', '#218F49'],
        ['基本-10', '#005EAD'],
        ['基本-11', '#5B1131'],
        ['基本-12', '#5D2B17'],
        ['基本-13', '#322B29'],
        ['基本-14', '#263F22'],
        ['基本-15', '#082A49'],
        ['基本-16', '#000000']
    ];
    const PALETTE_OPT = [
        ['OP-01', '#FCC3DE'],
        ['OP-02', '#F5A1C7'],
        ['OP-03', '#DD4A96'],
        ['OP-04', '#CF2884'],
        ['OP-05', '#B60069'],
        ['OP-06', '#F3A731'],
        ['OP-07', '#F0810E'],
        ['OP-08', '#762F15'],
        ['OP-09', '#AB1D22'],
        ['OP-10', '#620002'],
        ['OP-11', '#FFFAC2'],
        ['OP-12', '#FFE98C'],
        ['OP-13', '#AAC351'],
        ['OP-14', '#769D41'],
        ['OP-15', '#578B33'],
        ['OP-16', '#BEE9EF'],
        ['OP-17', '#00B0CE'],
        ['OP-18', '#00718C'],
        ['OP-19', '#0B318F'],
        ['OP-20', '#24374E'],
        ['OP-21', '#8B5CA3'],
        ['OP-22', '#63327D'],
        ['OP-23', '#452566'],
        ['OP-24', '#324125'],
        ['OP-25', '#00362D'],
        ['OP-26', '#C08741'],
        ['OP-27', '#995325'],
        ['OP-28', '#552E21'],
        ['OP-29', '#2B0A05'],
        ['OP-30', '#F7F7F7']
    ];

    const REGIONS = [
        'honshu'                  => ['本州', 2000],
        'hokkaido_shikoku_kyushu' => ['北海道・四国・九州', 2500],
        'okinawa'                 => ['沖縄', 5500],
    ];
    const MATERIALS = [
        'cut'  => 'カットパイル',
        'loop' => 'ループパイル',
    ];
    const VARIANTS = [
        'std' => 'A案：標準色のみ',
        'op3' => 'B案：標準色＋オプション3色',
        'max' => 'C案：最大表現',
    ];
    const STATUSES = [
        'received'      => '受付（プレビュー未送信）',
        'previews_sent' => 'プレビュー送信済み（お客様の選択待ち）',
        'rejected'      => 'どれも不可（作り直し）',
        'selected'      => '案を選択済み（決済待ち）',
        'paid'          => '決済完了（正式発注）',
        'cancelled'     => 'キャンセル',
    ];

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('init', [$this, 'register_post_type']);
        add_action('wp_mail_failed', function ($e) {
            if (is_wp_error($e)) {
                self::$mail_error = $e->get_error_message();
            }
        });
        add_action('template_redirect', [$this, 'no_cache']);
        add_shortcode(self::SHORTCODE, [$this, 'render_page']);
        foreach (['submit', 'select', 'pay', 'pay_finish', 'file', 'factory', 'contact', 'sample'] as $a) {
            add_action('wp_ajax_cfp_co_' . $a, [$this, 'ajax_' . $a]);
            add_action('wp_ajax_nopriv_cfp_co_' . $a, [$this, 'ajax_' . $a]);
        }
        add_action('wp_ajax_cfp_co_admin_get', [$this, 'ajax_admin_get']);
        add_action('wp_ajax_cfp_co_send_previews', [$this, 'ajax_send_previews']);
        add_action('wp_ajax_cfp_co_upload_psd', [$this, 'ajax_upload_psd']);
        add_action('admin_menu', [$this, 'admin_menu'], 20);
        add_action('admin_post_cfp_co_settings', [$this, 'handle_settings']);
        add_action('admin_post_cfp_co_status', [$this, 'handle_status']);
        add_action('admin_post_cfp_co_receipt', [$this, 'handle_receipt']);
        add_action('admin_post_cfp_co_delete', [$this, 'handle_delete']);
        add_action('admin_post_cfp_co_resend_paid', [$this, 'handle_resend_paid']);
        add_action('admin_post_cfp_co_create_page', [$this, 'handle_create_page']);
    }

    public function register_post_type() {
        register_post_type(self::POST_TYPE, [
            'label'               => 'カーペット注文',
            'public'              => false,
            'show_ui'             => false,
            'show_in_rest'        => false,
            'exclude_from_search' => true,
            'supports'            => ['title'],
        ]);
    }

    /* ---------------------------------------------------------- settings */

    public static function settings() {
        $s = get_option(self::OPT, []);
        return wp_parse_args(is_array($s) ? $s : [], [
            'admin_email'    => '',
            'factory_email'  => '',
            'factory_email2' => '',
            'factory_email3' => '',
            'factory_name'   => '工場ご担当者',
            'payjp_mode'     => 'test',
            'payjp_pk_test'  => '',
            'payjp_sk_test'  => '',
            'payjp_pk_live'  => '',
            'payjp_sk_live'  => '',
            'factory_on_paid' => 1,
            'simulator_public' => 1, // 壁紙・カーペットシミュレーション（特許ページ）をどなたにも表示する
            // 販売者情報（注文ページの「会社情報・特定商取引法に基づく表記」）
            'company_name'    => 'マッシュオフィス',
            'company_rep'     => '佐藤康之',
            'company_invoice' => 'T4810075608301',
            'company_address' => '栃木県宇都宮市下川俣町24-1',
            'company_tel'     => '050-5586-1657',
            'company_email'   => 'yasu@mush-office.com',
            'company_url'     => 'https://mush-office.com/carpet-order/#co-form',
        ]);
    }

    private static function admin_email() {
        $e = self::settings()['admin_email'];
        return is_email($e) ? $e : get_option('admin_email');
    }

    private static function payjp_keys() {
        $s = self::settings();
        $live = $s['payjp_mode'] === 'live';
        return [$live ? $s['payjp_pk_live'] : $s['payjp_pk_test'], $live ? $s['payjp_sk_live'] : $s['payjp_sk_test'], $live];
    }

    /** The URL of the page with [wallpaper_carpet_simulator] (the 特許ページ). */
    public static function patent_page_url() {
        $id = (int) get_option('cad_floor_plan_page_id');
        if ($id && get_post_status($id) && get_post_status($id) !== 'trash') {
            return get_permalink($id);
        }
        return self::find_page_with('[' . CFP_SIM_SHORTCODE);
    }

    /** Whether the simulator page (特許ページ) is shown to everyone (setting). Admins always see it. */
    public static function simulator_public() {
        return !empty(self::settings()['simulator_public']);
    }

    /** The URL of the page with [cfp_carpet_order] (the public 新ページ). */
    public static function order_page_url() {
        $id = self::page_id();
        return $id ? get_permalink($id) : self::find_page_with('[' . self::SHORTCODE);
    }

    /** The order page this plugin manages (0 if none). */
    private static function page_id() {
        $id = (int) get_option('cfp_co_page_id');
        $page = $id ? get_post($id) : null;
        return ($page && $page->post_type === 'page' && $page->post_status !== 'trash') ? $id : 0;
    }

    /**
     * Returns the ID of the public order page (固定ページ「カーペットのご注文」), creating it if needed.
     * A page that already has [cfp_carpet_order] is used as it is (and is not deleted on deactivation).
     */
    public static function ensure_page() {
        $id = self::page_id();
        if ($id) {
            return $id;
        }
        global $wpdb;
        $existing = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status IN ('publish','private','draft','pending','future') AND post_content LIKE %s ORDER BY ID ASC LIMIT 1",
            '%' . $wpdb->esc_like('[' . self::SHORTCODE) . '%'
        ));
        if ($existing) {
            update_option('cfp_co_page_id', $existing);
            update_option('cfp_co_page_created', 0);
            return $existing;
        }
        $new_id = wp_insert_post([
            'post_type'    => 'page',
            'post_status'  => 'publish',
            'post_title'   => 'カーペットのご注文',
            'post_name'    => 'carpet-order',
            'post_content' => '<!-- wp:shortcode -->[' . self::SHORTCODE . ']<!-- /wp:shortcode -->',
            'meta_input'   => CAD_Floor_Plan_Plugin::page_meta(),
        ], true);
        if (is_wp_error($new_id)) {
            return 0;
        }
        update_option('cfp_co_page_id', $new_id);
        update_option('cfp_co_page_created', 1);
        self::apply_share($new_id, CFP_PLUGIN_DIR . 'assets/img/og-carpet-order-photo.jpg', self::SHARE_ORDER);
        return (int) $new_id;
    }

    /**
     * LINE・SNSでリンクを送ったときの表示（OGP）：アイキャッチ画像と説明文を設定する（未設定のときだけ）。
     * Cocoon はアイキャッチを og:image に、メタディスクリプション（なければ抜粋）を og:description に使う。
     * アイキャッチはページには出さない（テンプレートの CSS で隠す）。
     */
    public static function apply_share($page_id, $file, $desc, $replace_prefix = '') {
        $page_id = (int) $page_id;
        if (!$page_id || get_post_type($page_id) !== 'page') {
            return;
        }
        // このプラグインが前に入れたアイキャッチ（ファイル名が $replace_prefix で始まる）なら、新しい画像に差し替える
        $old = (int) get_post_thumbnail_id($page_id);
        if ($old && $replace_prefix !== '') {
            $oldf = basename((string) get_attached_file($old));
            if (strpos($oldf, $replace_prefix) === 0 && strpos($oldf, pathinfo($file, PATHINFO_FILENAME)) !== 0) {
                delete_post_thumbnail($page_id);
                wp_delete_attachment($old, true);
            }
        }
        if (!has_post_thumbnail($page_id) && is_readable($file)) {
            $up = wp_upload_bits(basename($file), null, file_get_contents($file));
            if (empty($up['error'])) {
                $att = wp_insert_attachment([
                    'post_mime_type' => 'image/jpeg',
                    'post_title'     => get_the_title($page_id),
                    'post_status'    => 'inherit',
                ], $up['file'], $page_id);
                if ($att && !is_wp_error($att)) {
                    require_once ABSPATH . 'wp-admin/includes/image.php';
                    wp_update_attachment_metadata($att, wp_generate_attachment_metadata($att, $up['file']));
                    set_post_thumbnail($page_id, $att);
                }
            }
        }
        if (get_post_field('post_excerpt', $page_id) === '') {
            wp_update_post(['ID' => $page_id, 'post_excerpt' => $desc]);
        }
        if ((string) get_post_meta($page_id, 'the_page_meta_description', true) === '') {
            update_post_meta($page_id, 'the_page_meta_description', $desc);
        }
    }

    const SHARE_ORDER = 'デザイン画像とサイズを送るだけ。カーペットの色に置き換えたプレビューをメールでお届けし、案を選んでカードでお支払い。500mm角のオリジナル・プリントタイルカーペットのご注文ページです。';
    const SHARE_SIM = '写真・イラスト・ロゴを、カーペット・壁紙の色に置き換えてシミュレーション。お見積もり、お部屋のパース、CAD図面の読み込みまで、ブラウザだけで試せます。';

    /** Both pages' share settings (on update and when a page is created). */
    public static function apply_share_all() {
        $order = self::page_id();
        if ($order) {
            self::apply_share($order, CFP_PLUGIN_DIR . 'assets/img/og-carpet-order-photo.jpg', self::SHARE_ORDER, 'og-carpet-order');
        }
        $sim = (int) get_option('cad_floor_plan_page_id');
        if ($sim) {
            self::apply_share($sim, CFP_PLUGIN_DIR . 'assets/img/og-simulator.jpg', self::SHARE_SIM);
        }
    }

    /** Deletes the order page if this plugin created it (orders and settings are kept). */
    public static function remove_page() {
        $id = (int) get_option('cfp_co_page_id');
        if ($id && get_option('cfp_co_page_created') && get_post_type($id) === 'page') {
            wp_delete_post($id, true);
        }
        delete_option('cfp_co_page_id');
        delete_option('cfp_co_page_created');
    }

    public function handle_create_page() {
        if (!current_user_can('manage_options')) {
            wp_die('権限がありません。');
        }
        check_admin_referer('cfp_co_create_page');
        $id = self::ensure_page();
        wp_safe_redirect(admin_url('admin.php?page=cfp-carpet-orders&cfp_co=' . ($id ? 'page' : 'page_error')));
        exit;
    }

    /**
     * The 特許ページ differs for admins and visitors, and the 新ページ holds per-order links: keep page caches
     * (and caching plugins) from storing either page.
     */
    public function no_cache() {
        if (!is_singular()) {
            return;
        }
        $post = get_post();
        if (!$post || (!has_shortcode($post->post_content, self::SHORTCODE) && !has_shortcode($post->post_content, CFP_SIM_SHORTCODE))) {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        nocache_headers();
    }

    private static function find_page_with($needle) {
        global $wpdb;
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('page','post') AND post_status IN ('publish','private','draft') AND post_content LIKE %s ORDER BY ID DESC LIMIT 1",
            '%' . $wpdb->esc_like($needle) . '%'
        ));
        return $id ? get_permalink($id) : '';
    }

    /* ----------------------------------------------------------- pricing */

    public static function is_paid_color($name) {
        return strpos($name, 'OP-') === 0 && !in_array($name, self::FREE_OP, true);
    }

    /** The estimate, computed on the server: the same rules as the simulator (calculateEstimate). */
    public static function price($material, $w, $h, $region, $colors = null) {
        $area = ($w / 1000) * ($h / 1000);
        if ($material === 'cut') {
            $unit = $area < 1.0 ? 18400 : ($area < 10.0 ? 16300 : 14000);
        } else {
            $unit = $area < 1.0 ? 17500 : ($area < 10.0 ? 15500 : 13300);
        }
        $paid = [];
        if (is_array($colors)) {
            foreach ($colors as $c) {
                if (self::is_paid_color($c)) {
                    $paid[] = $c;
                }
            }
        }
        $free_limit = $area >= 50.0 ? 6 : ($area >= 10.0 ? 3 : 0); // 無料になるオプションカラーの数（10㎡以上は3色、50㎡以上は6色）
        $charge = max(0, count($paid) - $free_limit);
        $op = $charge * self::PRICE_PER_COLOR;
        $tiles_x = max(1, (int) ceil($w / 500));
        $tiles_y = max(1, (int) ceil($h / 500));
        $tiles = $tiles_x * $tiles_y;
        $per_box = $material === 'loop' ? 20 : 16;
        $boxes = max(1, (int) ceil($tiles / $per_box));
        $ship_box = isset(self::REGIONS[$region]) ? self::REGIONS[$region][1] : 2000;
        $base = (int) round($area * $unit);
        $subtotal = $base + $op;
        $shipping = $ship_box * $boxes;
        $tax = (int) round(($subtotal + $shipping) * self::TAX_RATE);
        return [
            'area' => round($area, 2), 'unit' => $unit, 'base' => $base, 'paid_colors' => $paid, 'paid_count' => count($paid),
            'free_applied' => min($free_limit, count($paid)), 'op' => $op, 'subtotal' => $subtotal, 'tiles' => $tiles,
            'tiles_x' => $tiles_x, 'tiles_y' => $tiles_y, 'boxes' => $boxes, 'shipping' => $shipping, 'tax' => $tax,
            'total' => $subtotal + $shipping + $tax,
        ];
    }

    /* ----------------------------------------------------------- storage */

    private static function base_dir() {
        $up = wp_upload_dir();
        $dir = trailingslashit($up['basedir']) . self::DIR;
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }
        if (!file_exists($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n");
        }
        if (!file_exists($dir . '/index.php')) {
            file_put_contents($dir . '/index.php', "<?php\n// Silence is golden.\n");
        }
        return $dir;
    }

    private static function order_dir($id) {
        $dir = self::base_dir() . '/order-' . (int) $id;
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }
        return $dir;
    }

    private static function get($id) {
        $id = (int) $id;
        if (!$id || get_post_type($id) !== self::POST_TYPE) {
            return null;
        }
        $o = get_post_meta($id, self::META, true);
        if (!is_array($o)) {
            return null;
        }
        $o['id'] = $id;
        return $o;
    }

    private static function save($o) {
        $id = (int) $o['id'];
        $data = $o;
        unset($data['id']);
        update_post_meta($id, self::META, $data);
    }

    private static function no($o) {
        return 'C' . str_pad((string) (int) $o['id'], 5, '0', STR_PAD_LEFT);
    }

    private static function log(&$o, $text) {
        $o['log'][] = [current_time('mysql'), $text];
    }

    /** The order with the customer's key (constant-time compare), or null. */
    private static function by_token($id, $t) {
        $o = self::get($id);
        if (!$o || !is_string($t) || $t === '' || !hash_equals((string) $o['token'], $t)) {
            return null;
        }
        return $o;
    }

    private static function select_url($o) {
        $page = $o['page_url'] ?: home_url('/');
        return add_query_arg(['cfp_co' => (int) $o['id'], 't' => $o['token']], $page);
    }

    private static function file_url($o, $f, $with_token = true) {
        $args = ['action' => 'cfp_co_file', 'id' => (int) $o['id'], 'f' => $f];
        if ($with_token) {
            $args['t'] = $o['token'];
        }
        return add_query_arg($args, admin_url('admin-ajax.php'));
    }

    /** 決済後のダウンロードリンク（ログインなしで開ける。注文ごとの鍵つき・期限つき）. */
    private static function download_url($o, $f) {
        return add_query_arg(['action' => 'cfp_co_file', 'id' => (int) $o['id'], 'f' => $f, 'k' => (string) ($o['dl_key'] ?? ''), 'dl' => 1], admin_url('admin-ajax.php'));
    }

    /** 決済完了メールに入れる、元データ・変換後データ・PSD のダウンロードリンク. */
    private static function download_lines($o) {
        if (empty($o['dl_key']) || empty($o['choice'])) {
            return '';
        }
        $k = $o['choice'];
        $c = $o['previews'][$k] ?? [];
        $px = '';
        $pp = self::path($o, 'preview_' . $k);
        if ($pp && is_readable($pp)) {
            $sz = @getimagesize($pp);
            $px = $sz ? '・' . $sz[0] . '×' . $sz[1] . 'px' : '';
        }
        $out = '▼ データのダウンロード（' . wp_date('Y年n月j日', (int) $o['dl_expires']) . 'まで有効）';
        if (self::has_source($o)) {
            $out .= "\n入稿データ（お客様のファイルそのまま：" . $o['original_name'] . '・' . size_format((int) $o['source_size']) . '）：' . "\n" . self::download_url($o, 'source');
            $out .= "\n元データ（入稿データから作った画像・" . $o['image_px'][0] . '×' . $o['image_px'][1] . 'px）：' . "\n" . self::download_url($o, 'original');
        } else {
            $out .= "\n元データ（" . $o['original_name'] . '・' . $o['image_px'][0] . '×' . $o['image_px'][1] . 'px）：' . "\n" . self::download_url($o, 'original');
        }
        $out .= "\n変換後データ（" . self::vlabel($o, $k) . '・' . count($c['colors'] ?? []) . '色・階調表現 ' . (int) ($c['dither'] ?? 0) . '%' . $px . '）：' . "\n" . self::download_url($o, 'preview_' . $k);
        if (self::has_psd($o, $k)) {
            $ps = $c['psd'];
            $out .= "\nPSD（実寸 1px＝1mm・" . (int) $ps['w'] . '×' . (int) $ps['h'] . 'px＝' . (int) $o['width'] . '×' . (int) $o['height'] . 'mm＋上下左右5mm・変換画像と割付のレイヤー・' . size_format((int) $ps['size']) . '）：' . "\n" . self::download_url($o, 'psd_' . $k);
            $out .= "\n\n▼ PSDの色（PSDを作ったときに実際に使われた色・" . count($ps['colors'] ?? []) . '色）';
            foreach ((array) ($ps['colors'] ?? []) as $pc) {
                $out .= "\n・" . $pc['name'] . '　' . (self::is_paid_color($pc['name']) ? '有料' : '無料');
            }
            $d = (int) ($ps['dither'] ?? 0);
            $out .= "\n\n▼ PSDの階調表現（誤差拡散）：" . $d . '%'
                . "\n　" . ($d === 0 ? 'ドットを使わず、色の境目をくっきり表現（メリハリ表現）' : ($d >= 100 ? 'ドットを最大限使って、中間の色をなめらかに表現（滑らか表現）' : 'ドットを使って中間の色を表現（0%＝メリハリ表現〜100%＝滑らか表現のうち ' . $d . '%）'))
                . "\n　PSDを作った日時：" . ($ps['made'] ?? '');
        } else {
            $out .= "\nPSD：作成されていません（特許ページの「カーペットのPSDを保存」で作れます）";
        }
        return $out . "\n※リンクを知っている人は誰でもダウンロードできます。転送するときはご注意ください。";
    }

    /* -------------------------------------------------------------- page */

    /** The public 新ページ: the order form, or (with ?cfp_co=&t=) the page to choose a conversion and pay. */
    public function render_page() {
        $file = CFP_PLUGIN_DIR . 'templates/carpet-order.html';
        if (!is_readable($file)) {
            return '<!-- carpet-order.html not found -->';
        }
        $id = isset($_GET['cfp_co']) ? absint($_GET['cfp_co']) : 0;
        $t = isset($_GET['t']) ? preg_replace('/[^A-Za-z0-9]/', '', wp_unslash($_GET['t'])) : '';
        $o = $id ? self::by_token($id, $t) : null;
        $cfg = [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('cfp_co'),
            'page_url' => get_permalink() ?: home_url(add_query_arg([])),
            'tax_rate' => self::TAX_RATE,
            'price_per_color' => self::PRICE_PER_COLOR,
            'regions'  => self::REGIONS,
            'mode'     => $id ? ($o ? 'select' : 'bad_link') : 'order',
            'max_area' => self::MAX_AREA,
            'max_side' => self::MAX_SIDE,
            'contact'  => self::contact_text(),
            'max_source' => min(self::MAX_SOURCE, wp_max_upload_size()),
            'upload_help' => self::upload_help_text(),
        ];
        if ($o) {
            list($pk, , $live) = self::payjp_keys();
            $cfg['order'] = self::public_view($o);
            $cfg['payjp_pk'] = $pk;
            $cfg['payjp_live'] = $live;
            $cfg['token'] = $o['token'];
            if ($pk !== '') {
                wp_enqueue_script('payjp', 'https://js.pay.jp/v2/pay.js', [], null, true);
            }
        }
        wp_enqueue_script('cfp-design-file', CFP_PLUGIN_URL . 'assets/js/design-file.js', [], CFP_VERSION, true);
        wp_enqueue_script('cfp-carpet-order', CFP_PLUGIN_URL . 'assets/js/carpet-order.js', ['cfp-design-file'], CFP_VERSION, true);
        wp_localize_script('cfp-carpet-order', 'cfpCarpetOrderConfig', $cfg);
        $html = file_get_contents($file);
        // 品質基準の全文は、シミュレーターと同じ文面を使う
        $html = str_replace('{{CFP_QUALITY_DOC}}', self::quality_doc(), $html);
        // 説明の画像（参考例・パイルの写真・制電／防炎マーク）と、無料サンプル請求のメール
        $html = str_replace('{{CFP_ASSET_URL}}', esc_url(CFP_PLUGIN_URL . 'assets/'), $html);
        $html = str_replace('{{CFP_PALETTE}}', self::palette_html(), $html);
        $html = str_replace('{{CFP_MARQUEE}}', self::marquee_html(), $html);
        $html = str_replace('{{CFP_COMPANY}}', self::company_html(), $html);
        $html = str_replace('{{CFP_CONTACT_LINKS}}', self::contact_links_html(), $html);
        $html = str_replace('{{CFP_UPLOAD_HELP}}', esc_html(self::upload_help_text()), $html);
        $html = CAD_Floor_Plan_Plugin::instance()->fill_badges($html);
        $html = CAD_Floor_Plan_Plugin::instance()->fill_photos($html);
        foreach (['CUT' => 'カットパイル', 'LOOP' => 'ループパイル'] as $k => $label) {
            $mail = 'mailto:' . self::admin_email() . '?subject=' . rawurlencode('【無料サンプル請求】' . $label)
                . '&body=' . rawurlencode($label . " の無料サンプルを希望します。\n\nお名前：\nお届け先ご住所：\n電話番号：\n\n※サンプルの発送には数日いただく場合があります。");
            $html = str_replace('{{CFP_SAMPLE_' . $k . '}}', esc_attr($mail), $html);
        }
        return $html;
    }

    /** The colour chips: the 16 standard colours and the option colours (OP-03・OP-05 are free). */
    private static function palette_html() {
        // 無料の印は、オプションカラーのうち無料の色（OP-03・OP-05）にだけ付ける（標準色は見出しに無料と書く）
        $chip = function ($c, $free_mark) {
            return '<li><span class="co-sw" style="background:' . esc_attr($c[1]) . '"></span><b>' . esc_html(self::shown_name($c[0])) . '</b>'
                . ($free_mark ? '<i>無料</i>' : '') . '</li>';
        };
        $free = '';
        foreach (self::PALETTE_FREE as $c) {
            $free .= $chip($c, false);
        }
        $opt = '';
        foreach (self::PALETTE_OPT as $c) {
            $opt .= $chip($c, !self::is_paid_color($c[0]));
        }
        return '<h3><span class="co-sq" aria-hidden="true"></span>標準色（16色・無料）</h3><ul class="co-pal co-pal-free">' . $free . '</ul>'
            . '<h3><span class="co-sq" aria-hidden="true"></span>有料オプションカラー（30色・一部無料）</h3><ul class="co-pal">' . $opt . '</ul>';
    }

    /** 注文ページに出す色名：「基本-01」は「標準色-01」と見せる（中の色名・工場への色名は「基本-01」のまま）. */
    private static function shown_name($name) {
        return preg_replace('/^基本-/u', '標準色-', (string) $name);
    }

    /** 色が流れる帯：標準色とオプションカラーの2段（同じ並びを2回入れて、切れ目なく流す）. */
    private static function marquee_html() {
        $row = function ($label, $list, $rev, $sec) {
            $items = '';
            foreach ($list as $c) {
                $items .= '<span><i style="background:' . esc_attr($c[1]) . '"></i>' . esc_html(self::shown_name($c[0])) . '</span>';
            }
            return '<div class="co-marquee' . ($rev ? ' is-rev' : '') . '"><p class="co-marquee-label"><span class="co-sq"></span>' . esc_html($label) . '</p>'
                . '<div class="co-marquee-view"><div class="co-marquee-track" style="--dur:' . $sec . 's">' . $items . $items . '</div></div></div>';
        };
        // 速さは、前の帯（48秒で16色）の1.5倍：1色あたり 2秒
        return '<div class="co-marquees" aria-hidden="true">'
            . $row('標準色（16色）', self::PALETTE_FREE, false, count(self::PALETTE_FREE) * 2)
            . $row('オプションカラー（30色）', self::PALETTE_OPT, true, count(self::PALETTE_OPT) * 2)
            . '</div>';
    }

    /** 会社情報・特定商取引法に基づく表記（settings → 販売者情報）. */
    private static function company_html() {
        $s = self::settings();
        $row = function ($k, $v, $raw = false) {
            return $v === '' ? '' : '<dt>' . esc_html($k) . '</dt><dd>' . ($raw ? $v : esc_html($v)) . '</dd>';
        };
        // 自分のサイトのページ（注文フォームなど）は同じタブで、ほかのサイトは別のタブで開く
        $own = wp_parse_url($s['company_url'], PHP_URL_HOST) === wp_parse_url(home_url(), PHP_URL_HOST);
        $url = $s['company_url'] !== '' ? '<a href="' . esc_url($s['company_url']) . '"' . ($own ? '' : ' target="_blank" rel="noopener"') . '>' . esc_html($s['company_url']) . '</a>' : '';
        $mail = is_email($s['company_email']) ? '<a href="' . esc_attr('mailto:' . $s['company_email']) . '">' . esc_html($s['company_email']) . '</a>' : '';
        return '<dl>'
            . $row('販売事業者', $s['company_name'])
            . $row('代表', $s['company_rep'])
            . $row('適格請求書発行事業者登録番号', $s['company_invoice'])
            . $row('所在地', $s['company_address'])
            . $row('電話', $s['company_tel'])
            . $row('メール', $mail, true)
            . $row('ホームページ', $url, true)
            . $row('製造', $s['company_name'])
            . $row('販売価格', 'ご注文ページの価格表と、プレビューでお選びいただく案の金額（税込・送料込み）')
            . $row('商品代金以外の費用', '送料（1箱あたり：本州 2,000円／北海道・四国・九州 2,500円／沖縄 5,500円・税別）、有料オプションカラー（1色 10,000円・税別）、特注カラー（パレットにない色：1色 35,000円・税別）')
            . $row('お支払い方法', 'クレジットカード（PAY.JP）')
            . $row('お支払い時期', 'プレビューの案をお選びいただいた後、ご注文時にお支払いいただきます')
            . $row('お届け時期', 'お支払い確定後、約20営業日で発送します（時期により納期は前後します）。正確な制作納期（出荷日）は、正式発注後お伝えします')
            . $row('キャンセル', 'ご注文（発注）後3日以内は無料でキャンセルを承ります。それ以降はお受けできません')
            . $row('返品・不良品', 'オーダーメイド品のため、お客様のご都合による返品はお受けできません。製品の不良は「品質基準管理書」に沿って対応します')
            . '</dl>';
    }

    /** The 品質基準 text from the simulator template (one source for both pages). */
    private static function quality_doc() {
        $src = @file_get_contents(CFP_PLUGIN_DIR . 'templates/wallpaper-carpet-tool.php');
        if (!$src) {
            return '';
        }
        $a = strpos($src, '<div class="cfp-qs" id="cc-quality-doc"');
        $b = $a === false ? false : strpos($src, '<div class="qs-end">', $a);
        if ($a === false || $b === false) {
            return '';
        }
        $c = strpos($src, '</div>', $b);
        $inner = substr($src, $a, $c + 6 - $a);
        $inner = str_replace('id="cc-quality-doc"', 'id="co-quality-doc"', $inner);
        return $inner . "\n      </div>";
    }

    /** What the customer may see of an order. */
    private static function public_view($o) {
        $vars = [];
        foreach (array_keys(self::VARIANTS) as $k) {
            $label = self::vlabel($o, $k);
            if (empty($o['previews'][$k])) {
                continue;
            }
            $p = self::price($o['material'], $o['width'], $o['height'], $o['region'], $o['previews'][$k]['colors']);
            $vars[] = [
                'key' => $k, 'label' => $label, 'img' => self::file_url($o, 'preview_' . $k),
                'colors' => count($o['previews'][$k]['colors']), 'paid' => $p['paid_colors'], 'op' => $p['op'],
                'free_applied' => $p['free_applied'], 'total' => $p['total'], 'subtotal' => $p['subtotal'],
                'shipping' => $p['shipping'], 'tax' => $p['tax'],
            ];
        }
        return [
            'no' => self::no($o), 'status' => $o['status'], 'status_label' => self::STATUSES[$o['status']] ?? $o['status'],
            'name' => $o['name'], 'material' => self::MATERIALS[$o['material']] ?? $o['material'],
            'width' => $o['width'], 'height' => $o['height'], 'region' => self::REGIONS[$o['region']][0] ?? '',
            'variants' => $vars, 'message' => $o['preview_message'] ?? '', 'choice' => $o['choice'] ?? '',
            'amount' => $o['amount'] ?? 0, 'lead_time' => $o['lead_time'] ?? '', 'ship_date' => ($o['status'] === 'paid' && !empty($o['paid_at'])) ? self::ship_plan_text($o['ship_plan'] ?? self::ship_plan($o)) : '',
            'shipped' => !empty($o['shipped']) ? ['date' => $o['shipped']['date'], 'tracking' => $o['shipped']['tracking'], 'url' => self::tracking_url($o['shipped']['tracking'])] : null,
        ];
    }

    /* -------------------------------------------------------------- AJAX */

    private static function fail($msg, $code = 400) {
        wp_send_json_error(['message' => $msg], $code);
    }

    private static function text($k, $multi = false) {
        if (!isset($_POST[$k])) {
            return '';
        }
        $v = wp_unslash($_POST[$k]);
        return $multi ? sanitize_textarea_field($v) : sanitize_text_field($v);
    }

    private static function rate_ok($bucket, $limit) {
        if (current_user_can('manage_options')) {
            return true;
        }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $key = 'cfp_co_' . $bucket . '_' . md5($ip);
        $n = (int) get_transient($key);
        if ($n >= $limit) {
            return false;
        }
        set_transient($key, $n + 1, HOUR_IN_SECONDS);
        return true;
    }

    /** 発注（新ページ）：注文を作り、お客様・管理者・工場へメール。 */
    public function ajax_submit() {
        check_ajax_referer('cfp_co', 'nonce');
        if (!self::rate_ok('submit', self::RATE_PER_HOUR)) {
            self::fail('短い時間に送信が続いたため、受け付けを止めています。しばらくしてからお試しください。', 429);
        }
        $material = self::text('material');
        $region = self::text('region');
        $w = (int) self::text('width');
        $h = (int) self::text('height');
        $name = self::text('name');
        $company = self::text('company');
        $tel = self::text('tel');
        $email = sanitize_email(self::text('email'));
        $address = self::text('address');
        $memo = self::text('memo', true);
        $receipt = !empty($_POST['receipt']);
        if (!isset(self::MATERIALS[$material]) || !isset(self::REGIONS[$region])) {
            self::fail('仕様またはお届け先地域を選んでください。');
        }
        if ($w < 500 || $h < 500 || $w % 500 || $h % 500) {
            self::fail('サイズは500mm単位で入力してください。');
        }
        if ($w > self::MAX_SIDE || $h > self::MAX_SIDE || ($w / 1000) * ($h / 1000) > self::MAX_AREA) {
            self::fail(self::MAX_AREA . '㎡（1辺 ' . (self::MAX_SIDE / 1000) . 'm）をこえるご注文は、このフォームではお受けできません。' . self::contact_text());
        }
        if ($name === '' || $tel === '' || !is_email($email) || $address === '') {
            self::fail('お名前・電話番号・メールアドレス・ご住所を入力してください。');
        }
        if (empty($_POST['copyright_ok']) || empty($_POST['quality_ok'])) {
            self::fail('著作権の確認と品質基準への同意が必要です。');
        }
        if (empty($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            self::fail('デザイン画像を選んでください。');
        }
        $f = $_FILES['image'];
        if ($f['size'] > self::MAX_UPLOAD) {
            self::fail('画像が大きすぎます（' . size_format(self::MAX_UPLOAD) . 'まで）。' . self::upload_help_text());
        }
        $info = @getimagesize($f['tmp_name']);
        $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
        if (!$info || !isset($types[$info[2]])) {
            self::fail('JPEG・PNG・GIF・WebP の画像を選んでください。');
        }
        $ext = $types[$info[2]];
        // 入稿データ（PSD・AI）の元のファイル：ブラウザで作った確認用の画像（image）と一緒に届く
        $src = null;
        if (!empty($_FILES['source']) && $_FILES['source']['error'] !== UPLOAD_ERR_NO_FILE) {
            $sf = $_FILES['source'];
            if ($sf['error'] === UPLOAD_ERR_INI_SIZE || $sf['error'] === UPLOAD_ERR_FORM_SIZE || $sf['size'] > self::MAX_SOURCE) {
                self::fail('PSD・AI のファイルが大きすぎて受け付けられませんでした（' . size_format(min(self::MAX_SOURCE, wp_max_upload_size())) . 'まで）。JPEG・PNG で書き出してお送りください。' . self::upload_help_text());
            }
            if ($sf['error'] !== UPLOAD_ERR_OK) {
                self::fail('PSD・AI のファイルを受け取れませんでした。もう一度お試しください。' . self::upload_help_text());
            }
            $head = (string) @file_get_contents($sf['tmp_name'], false, null, 0, 1024);
            $sext = strtolower(pathinfo((string) $sf['name'], PATHINFO_EXTENSION));
            if (strpos($head, '8BPS') === 0 && in_array($sext, ['psd', 'psb'], true)) {
                $src = ['ext' => $sext, 'f' => $sf];
            } elseif ($sext === 'ai' && (strpos($head, '%PDF') !== false || strpos($head, '%!PS-Adobe') !== false)) {
                $src = ['ext' => 'ai', 'f' => $sf];
            } else {
                self::fail('PSD・AI のファイルとして確認できませんでした。');
            }
        }
        $page_url = esc_url_raw(self::text('page_url'));
        if ($page_url === '' || wp_parse_url($page_url, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) {
            $page_url = self::find_page_with('[' . self::SHORTCODE) ?: home_url('/');
        }
        $id = wp_insert_post(['post_type' => self::POST_TYPE, 'post_status' => 'publish', 'post_title' => $name], true);
        if (is_wp_error($id)) {
            self::fail('注文を保存できませんでした。');
        }
        $dir = self::order_dir($id);
        $orig = 'original.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $orig)) {
            wp_delete_post($id, true);
            self::fail('画像を保存できませんでした。');
        }
        $source = '';
        if ($src) {
            $source = 'source.' . $src['ext'];
            if (!move_uploaded_file($src['f']['tmp_name'], $dir . '/' . $source)) {
                $source = '';
            }
        }
        $o = [
            'id' => $id, 'status' => 'received', 'token' => wp_generate_password(32, false, false),
            'created' => current_time('mysql'), 'material' => $material, 'width' => $w, 'height' => $h, 'region' => $region,
            'name' => $name, 'company' => $company, 'tel' => $tel, 'email' => $email, 'address' => $address,
            'memo' => $memo, 'receipt' => $receipt, 'page_url' => $page_url,
            'original' => $orig, 'original_name' => sanitize_file_name($src ? $src['f']['name'] : $f['name']), 'image_px' => [$info[0], $info[1]],
            'source' => $source, 'source_size' => $source !== '' ? (int) $src['f']['size'] : 0,
            'previews' => [], 'log' => [],
        ];
        self::log($o, '発注（受付）');
        wp_update_post(['ID' => $id, 'post_title' => self::no($o) . ' ' . $name]);
        self::save($o);
        self::mail_received($o);
        self::mail_admin_new($o);
        self::mail_factory($o, 'inquiry');
        self::flush_mail_log($o);
        self::save($o);
        wp_send_json_success(['no' => self::no($o)]);
    }

    /** お問い合わせ欄のメール・電話のボタン（設定の会社のメール・電話）. */
    private static function contact_links_html() {
        $s = self::settings();
        $out = '';
        if ($s['company_tel'] !== '') {
            $out .= '<a href="' . esc_attr('tel:' . preg_replace('/[^\d+]/', '', $s['company_tel'])) . '">電話 ' . esc_html($s['company_tel']) . '</a>';
        }
        if (is_email($s['company_email'])) {
            $out .= '<a href="' . esc_attr('mailto:' . $s['company_email']) . '">メール ' . esc_html($s['company_email']) . '</a>';
        }
        return $out !== '' ? '<div class="co-contact-links">' . $out . '</div>' : '';
    }

    /** 無料サンプル請求（注文ページの別ウィンドウから）：管理者へ内容を送り、お客様へ受付の控えを送る. */
    public function ajax_sample() {
        check_ajax_referer('cfp_co', 'nonce');
        if (self::text('website') !== '') {
            wp_send_json_success(['ok' => true]);
        }
        if (!self::rate_ok('sample', 5)) {
            self::fail('短い時間に送信が続いたため、受け付けを止めています。しばらくしてからお試しください。', 429);
        }
        $kinds = ['cut' => 'カットパイル', 'loop' => 'ループパイル', 'both' => 'カットパイル・ループパイルの両方'];
        $kind = $kinds[self::text('kind')] ?? $kinds['cut'];
        $name = mb_substr(self::text('name'), 0, 100);
        $company = mb_substr(self::text('company'), 0, 100);
        $address = mb_substr(self::text('address'), 0, 200);
        $tel = mb_substr(self::text('tel'), 0, 40);
        $email = sanitize_email(self::text('email'));
        $memo = mb_substr(self::text('memo', true), 0, 1000);
        if ($name === '' || $address === '' || $tel === '' || !is_email($email)) {
            self::fail('お名前・お届け先ご住所・電話番号・メールアドレスを入力してください。');
        }
        $info = "ご希望のサンプル：" . $kind . "\nお名前：" . $name . ($company !== '' ? "\n法人名・屋号：" . $company : '')
            . "\nお届け先ご住所：" . $address . "\n電話：" . $tel . "\nメール：" . $email . ($memo !== '' ? "\n\nご要望：\n" . $memo : '');
        $ok = self::send_mail('管理者', self::admin_email(), '【無料サンプル請求】' . $kind . '（' . $name . ' 様）', "カーペット注文ページから、無料サンプルのご請求がありました。\nこのメールに返信すると、お客様に届きます。\n\n" . $info, self::headers($email));
        if (!$ok) {
            self::fail('送信できませんでした。お手数ですが、メールまたはお電話でご連絡ください。', 500);
        }
        $brand = self::settings()['company_name'] !== '' ? self::settings()['company_name'] : get_bloginfo('name');
        self::send_mail('お客様', $email, '【' . $brand . '】無料サンプルのご請求を受け付けました', $name . " 様\n\n無料サンプルのご請求ありがとうございます。下記の内容で受け付けました。担当者より発送いたします（発送には数日いただく場合があります）。\n\n" . $info . "\n\n--------------------------------------------------\n" . get_bloginfo('name') . "\n" . home_url('/'), self::headers(self::admin_email()));
        wp_send_json_success(['ok' => true]);
    }

    /** お問い合わせ欄から：管理者へ内容を送り、お客様へ受付の控えを送る. */
    public function ajax_contact() {
        check_ajax_referer('cfp_co', 'nonce');
        // ボット避け：見えない欄に何か入っていたら、受け付けたふりをして何もしない
        if (self::text('website') !== '') {
            wp_send_json_success(['ok' => true]);
        }
        if (!self::rate_ok('contact', 5)) {
            self::fail('短い時間に送信が続いたため、受け付けを止めています。しばらくしてからお試しください。', 429);
        }
        $name = mb_substr(self::text('name'), 0, 100);
        $company = mb_substr(self::text('company'), 0, 100);
        $email = sanitize_email(self::text('email'));
        $tel = mb_substr(self::text('tel'), 0, 40);
        $body = mb_substr(self::text('body', true), 0, 3000);
        if ($name === '' || !is_email($email) || $body === '') {
            self::fail('お名前・メールアドレス・お問い合わせ内容を入力してください。');
        }
        $info = "お名前：" . $name . ($company !== '' ? "\n法人名・屋号：" . $company : '') . "\nメール：" . $email . ($tel !== '' ? "\n電話：" . $tel : '')
            . "\n\nお問い合わせ内容：\n" . $body;
        $ok = self::send_mail('管理者', self::admin_email(), '【カーペット】お問い合わせ（' . $name . ' 様）', "カーペット注文ページから、お問い合わせがありました。\nこのメールに返信すると、お客様に届きます。\n\n" . $info . "\n\nページ：" . esc_url_raw(self::text('page_url')), self::headers($email));
        if (!$ok) {
            self::fail('送信できませんでした。お手数ですが、メールまたはお電話でお問い合わせください。', 500);
        }
        $sign = "\n\n--------------------------------------------------\n" . get_bloginfo('name') . "\n" . home_url('/');
        self::send_mail('お客様', $email, '【' . (self::settings()['company_name'] !== '' ? self::settings()['company_name'] : get_bloginfo('name')) . '】お問い合わせを受け付けました', $name . " 様\n\nお問い合わせありがとうございます。下記の内容で受け付けました。担当者より折り返しご連絡いたします。\n\n" . $info . $sign, self::headers(self::admin_email()));
        wp_send_json_success(['ok' => true]);
    }

    /** お客様が案を選ぶ（std/op3/max）、または どれも不可（ng＋コメント）。 */
    public function ajax_select() {
        check_ajax_referer('cfp_co', 'nonce');
        $o = self::by_token(absint($_POST['id'] ?? 0), (string) ($_POST['t'] ?? ''));
        if (!$o) {
            self::fail('このリンクは使えません。', 403);
        }
        if (!in_array($o['status'], ['previews_sent', 'selected'], true)) {
            self::fail('いまは案を選べない状態です（' . (self::STATUSES[$o['status']] ?? '') . '）。');
        }
        $choice = self::text('choice');
        $comment = self::text('comment', true);
        if ($choice === 'ng') {
            $o['status'] = 'rejected';
            $o['choice'] = '';
            $o['reject_comment'] = $comment;
            self::log($o, 'お客様：どれも不可' . ($comment !== '' ? '（' . $comment . '）' : ''));
            self::save($o);
            self::mail_admin($o, '【カーペット注文 ' . self::no($o) . '】お客様から「どれも不可」の返信', "お客様が、送ったプレビューのどれも希望と違うと返信しました。\n\nコメント：\n" . ($comment !== '' ? $comment : '（なし）') . "\n\n特許ページで作り直して、もう一度プレビューを送ってください：\n" . self::admin_convert_url($o));
            self::mail_customer($o, '【ご注文 ' . self::no($o) . '】ご返信ありがとうございます', $o['name'] . " 様\n\nご返信ありがとうございます。いただいたご要望をもとに、担当者が色の変換を作り直し、あらためてプレビューをお送りします。\n\nご要望：\n" . ($comment !== '' ? $comment : '（なし）'));
            wp_send_json_success(['order' => self::public_view($o)]);
        }
        if (!isset(self::VARIANTS[$choice]) || empty($o['previews'][$choice])) {
            self::fail('案を選んでください。');
        }
        $p = self::price($o['material'], $o['width'], $o['height'], $o['region'], $o['previews'][$choice]['colors']);
        $o['status'] = 'selected';
        $o['choice'] = $choice;
        $o['amount'] = $p['total'];
        $o['price'] = $p;
        self::log($o, 'お客様：' . self::vlabel($o, $choice) . ' を選択（' . number_format($p['total']) . '円）');
        self::save($o);
        self::mail_admin($o, '【カーペット注文 ' . self::no($o) . '】お客様が ' . self::vlabel($o, $choice) . ' を選びました（決済待ち）', 'お客様が ' . self::vlabel($o, $choice) . ' を選びました。金額：' . number_format($p['total']) . "円（税込）。決済が済むと、あらためてお知らせします。");
        wp_send_json_success(['order' => self::public_view($o)]);
    }

    private static function payjp($method, $path, $body = null) {
        list(, $sk) = self::payjp_keys();
        if ($sk === '') {
            return new WP_Error('cfp_payjp', 'PAY.JP の秘密鍵が設定されていません（管理画面で設定してください）。');
        }
        $args = ['method' => $method, 'timeout' => 30, 'headers' => ['Authorization' => 'Basic ' . base64_encode($sk . ':')]];
        if ($body !== null) {
            $args['body'] = $body;
        }
        $r = wp_remote_request('https://api.pay.jp/v1/' . $path, $args);
        if (is_wp_error($r)) {
            return $r;
        }
        $j = json_decode(wp_remote_retrieve_body($r), true);
        if (!is_array($j)) {
            return new WP_Error('cfp_payjp', 'PAY.JP の応答を読み取れませんでした。');
        }
        if (isset($j['error'])) {
            $code = (int) wp_remote_retrieve_response_code($r);
            $type = (string) ($j['error']['type'] ?? '');
            if ($code === 401 || $type === 'auth_error') {
                // 鍵の設定の誤り：お客様には中身を見せず、管理者向けの詳しい内容は別に持つ
                return new WP_Error('cfp_payjp_key', '現在カード決済を受け付けられません。お手数ですが、このページの「会社情報」のメール・電話でお問い合わせください。', ['admin' => 'PAY.JP の秘密鍵が正しくありません（' . (string) ($j['error']['message'] ?? '') . '）。管理画面「カーペット注文」の設定で、' . (self::payjp_keys()[2] ? '本番' : 'テスト') . '用の秘密鍵を入れ直してください。']);
            }
            return new WP_Error('cfp_payjp', 'カード決済できませんでした：' . (string) ($j['error']['message'] ?? ''));
        }
        return $j;
    }

    /** 決済：カードのトークンで支払いを作る（3Dセキュア）。認証が要るときは支払いIDを返し、画面で認証してから pay_finish。 */
    public function ajax_pay() {
        check_ajax_referer('cfp_co', 'nonce');
        $o = self::by_token(absint($_POST['id'] ?? 0), (string) ($_POST['t'] ?? ''));
        if (!$o) {
            self::fail('このリンクは使えません。', 403);
        }
        if ($o['status'] !== 'selected' || empty($o['amount'])) {
            self::fail($o['status'] === 'paid' ? 'お支払いは完了しています。' : '先に案を選んでください。');
        }
        $tok = preg_replace('/[^A-Za-z0-9_]/', '', (string) ($_POST['card_token'] ?? ''));
        if ($tok === '') {
            self::fail('カード情報を確認できませんでした。');
        }
        $lock = 'cfp_co_paylock_' . $o['id'];
        if (get_transient($lock)) {
            self::fail('お支払いの処理中です。しばらくお待ちください。');
        }
        set_transient($lock, 1, 60);
        $ch = self::payjp('POST', 'charges', [
            'card' => $tok, 'amount' => (int) $o['amount'], 'currency' => 'jpy', 'capture' => 'true', 'three_d_secure' => 'true',
            'description' => 'カーペット注文 ' . self::no($o), 'metadata[order]' => self::no($o),
        ]);
        delete_transient($lock);
        if (is_wp_error($ch)) {
            $d = $ch->get_error_data();
            self::log($o, '決済できませんでした：' . (is_array($d) && !empty($d['admin']) ? $d['admin'] : $ch->get_error_message()));
            if ($ch->get_error_code() === 'cfp_payjp_key' && !get_transient('cfp_co_keyerr_mail')) {
                set_transient('cfp_co_keyerr_mail', 1, HOUR_IN_SECONDS);
                self::mail_admin($o, '【カーペット注文 ' . self::no($o) . '】カード決済ができません（PAY.JP の鍵の設定）', 'お客様がお支払いしようとしましたが、PAY.JP に断られました。' . "\n\n" . $d['admin'] . "\n\n設定を直したら、お客様に「もう一度お支払いください」とご連絡ください（同じリンクからお支払いできます）。");
            }
            self::flush_mail_log($o);
            self::save($o);
            self::fail($ch->get_error_message());
        }
        $o['charge_id'] = (string) $ch['id'];
        self::log($o, '決済を開始（' . $o['charge_id'] . '・3Dセキュア ' . ($ch['three_d_secure_status'] ?? '') . '）');
        self::save($o);
        if (!empty($ch['paid'])) {
            $this->mark_paid($o, $ch);
            wp_send_json_success(['done' => true, 'order' => self::public_view($o)]);
        }
        wp_send_json_success(['done' => false, 'charge_id' => $o['charge_id']]);
    }

    /** 3Dセキュアの認証のあと：支払いを確かめて完了させる。 */
    public function ajax_pay_finish() {
        check_ajax_referer('cfp_co', 'nonce');
        $o = self::by_token(absint($_POST['id'] ?? 0), (string) ($_POST['t'] ?? ''));
        if (!$o || empty($o['charge_id'])) {
            self::fail('このリンクは使えません。', 403);
        }
        if ($o['status'] === 'paid') {
            wp_send_json_success(['done' => true, 'order' => self::public_view($o)]);
        }
        $ch = self::payjp('GET', 'charges/' . rawurlencode($o['charge_id']));
        if (is_wp_error($ch)) {
            self::fail($ch->get_error_message());
        }
        $tds = (string) ($ch['three_d_secure_status'] ?? '');
        if (empty($ch['paid'])) {
            if (!in_array($tds, ['verified', 'attempted'], true)) {
                self::log($o, '3Dセキュアの認証が完了しませんでした（' . $tds . '）');
                self::save($o);
                self::fail('カードの本人認証（3Dセキュア）が完了しませんでした。もう一度お試しください。');
            }
            $ch = self::payjp('POST', 'charges/' . rawurlencode($o['charge_id']) . '/tds_finish');
            if (is_wp_error($ch)) {
                self::fail($ch->get_error_message());
            }
        }
        if (empty($ch['paid'])) {
            self::fail('お支払いを確認できませんでした。');
        }
        if ((int) $ch['amount'] !== (int) $o['amount']) {
            self::fail('金額が一致しません。お手数ですがお問い合わせください。');
        }
        $this->mark_paid($o, $ch);
        wp_send_json_success(['done' => true, 'order' => self::public_view($o)]);
    }

    private function mark_paid(&$o, $ch) {
        $o['status'] = 'paid';
        $o['paid_at'] = current_time('mysql');
        // 出荷予定日：工場が回答した納期（営業日）を、お支払いの日から数えた日付（工場の回答がなければ標準の20営業日）
        $o['ship_plan'] = self::ship_plan($o);
        // 元データと選ばれた案の変換後データは、サーバーに残し、決済完了メールにダウンロードリンクを入れる
        $o['dl_key'] = wp_generate_password(32, false, false);
        $o['dl_expires'] = time() + self::DL_DAYS * DAY_IN_SECONDS;
        // PSD：選ばれた案の1つだけを残し、ほかの案の仮のPSDは削除する
        foreach (array_keys(self::VARIANTS) as $vk) {
            if ($vk === $o['choice'] || empty($o['previews'][$vk]['psd'])) {
                continue;
            }
            $p = self::path($o, 'psd_' . $vk);
            if ($p !== '' && file_exists($p)) {
                @unlink($p);
            }
            unset($o['previews'][$vk]['psd']);
        }
        if (!empty($ch['card']['last4'])) {
            $o['card'] = ['brand' => sanitize_text_field((string) ($ch['card']['brand'] ?? '')), 'last4' => preg_replace('/\D/', '', (string) $ch['card']['last4'])];
        }
        self::log($o, '決済完了（' . number_format((int) $ch['amount']) . '円・' . $ch['id'] . '）');
        $o['charge_id'] = (string) $ch['id'];
        self::save($o);
        // このあとの処理（領収書・メール）で止まってしまったら、その理由を注文の記録に残す
        $oid = (int) $o['id'];
        register_shutdown_function(function () use ($oid) {
            $err = error_get_last();
            if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $x = self::get($oid);
                if ($x) {
                    self::flush_mail_log($x);
                    self::log($x, '決済完了のあとの処理が途中で止まりました：' . mb_substr($err['message'], 0, 300) . '（' . basename($err['file']) . ':' . $err['line'] . '）');
                    self::save($x);
                }
            }
        });
        $this->send_paid_mails($o);
    }

    /** 決済完了のメール（お客様・管理者・工場）。領収書（PDF）も作る。管理画面から送り直すときも使う. */
    private function send_paid_mails(&$o) {
        // 領収書（PDF）を作っておく。「領収書が必要」のお客様には、決済完了のメールに添付する
        $receipt = '';
        try {
            $receipt = self::make_receipt($o);
        } catch (\Throwable $e) {
            self::log($o, '領収書を作れませんでした：' . $e->getMessage());
        }
        if (empty($o['ship_plan'])) {
            $o['ship_plan'] = self::ship_plan($o);
        }
        // お客様・工場で共通の出荷予定日：工場の納期回答の日数（回答がなければ標準の20営業日）をお支払いの日から数えた日付
        unset($o['ship_plan_customer']);
        $ship_line = '出荷予定日：' . self::ship_plan_text($o['ship_plan']) . 'ごろ（お支払いから約' . (int) $o['ship_plan']['days'] . '営業日。時期により納期は前後します）'
            . "\nお届けは、出荷日の翌日〜数日後です（地域により異なります）。";
        self::save($o);
        $p = $o['price'];
        $lines = self::spec_lines($o) . "\n選んだ案：" . self::vlabel($o, $o['choice']) . "\n使う色：" . implode('、', $o['previews'][$o['choice']]['colors'])
            . "\n階調表現（誤差拡散）：" . (int) ($o['previews'][$o['choice']]['dither'] ?? ($o['dither'] ?? 0)) . '%'
            . "\nお支払い金額：" . number_format($p['total']) . "円（税込・うち消費税 " . number_format($p['tax']) . "円）"
            . (self::settings()['company_invoice'] !== '' ? "\n" . self::settings()['company_name'] . "（適格請求書発行事業者登録番号：" . self::settings()['company_invoice'] . "）" : '');
        self::mail_customer($o, '【ご注文 ' . self::no($o) . '】お支払いが完了しました（正式ご注文）', $o['name'] . " 様\n\nお支払いを確認しました。正式にご注文を承りました。製作に入り、発送の準備ができましたらご連絡いたします。" . "\n" . $ship_line . "\n\n" . $lines . "\n\n※ご注文（発注）後3日以内は無料でキャンセルを承ります。それ以降のキャンセルはお受けできません。" . (!empty($o['receipt']) && $receipt !== '' ? "\n\n領収書（PDF）を添付いたします（領収書番号：" . $o['receipt_no'] . "）。" : ''), array_filter([self::path($o, 'preview_' . $o['choice']), !empty($o['receipt']) ? $receipt : '']));
        self::mail_admin($o, '【カーペット注文 ' . self::no($o) . '】決済完了（正式発注）', "決済が完了しました。\n\n出荷予定日（お客様・工場に共通）：" . self::ship_plan_text($o['ship_plan']) . '（' . ($o['ship_plan']['from_reply'] ? '工場の納期回答 ' : '工場の回答がないため標準の ') . (int) $o['ship_plan']['days'] . '営業日）'
            . "\n\n" . $lines . "\nPAY.JP 支払いID：" . $o['charge_id'] . "\n\n" . self::download_lines($o) . "\n\n" . self::customer_lines($o));
        if (!empty(self::settings()['factory_on_paid'])) {
            self::mail_factory($o, 'order');
        }
        self::flush_mail_log($o);
        self::save($o);
    }

    /** 管理画面：決済完了のメール（お客様・管理者・工場）を送り直す. */
    public function handle_resend_paid() {
        if (!current_user_can('manage_options')) {
            wp_die('権限がありません。');
        }
        $id = absint($_POST['id'] ?? 0);
        check_admin_referer('cfp_co_resend_' . $id);
        $o = self::get($id);
        if (!$o || $o['status'] !== 'paid') {
            wp_die('支払い済みの注文が見つかりません。');
        }
        self::log($o, '管理者が決済完了のメールを送り直し');
        $this->send_paid_mails($o);
        wp_safe_redirect(admin_url('admin.php?page=cfp-carpet-orders&cfp_co=resent'));
        exit;
    }

    /** 画像：お客様は鍵でプレビューだけ、管理者は元画像も。 */
    public function ajax_file() {
        $id = absint($_GET['id'] ?? 0);
        $f = sanitize_key($_GET['f'] ?? '');
        $admin = current_user_can('manage_options');
        $key = (string) ($_GET['k'] ?? '');
        if ($admin) {
            $o = self::get($id);
            $allowed = ['preview_std', 'preview_op3', 'preview_max', 'original', 'source', 'psd_std', 'psd_op3', 'psd_max'];
        } elseif ($key !== '') {
            // 決済後のダウンロードリンク：支払い済みの注文の、元データと選ばれた案の変換後データだけ（期限つき）
            $o = self::get($id);
            if ($o && (($o['status'] ?? '') !== 'paid' || empty($o['dl_key']) || !hash_equals((string) $o['dl_key'], $key) || time() > (int) ($o['dl_expires'] ?? 0))) {
                $o = null;
            }
            $allowed = $o ? ['original', 'source', 'preview_' . $o['choice'], 'psd_' . $o['choice']] : [];
        } else {
            $o = self::by_token($id, (string) ($_GET['t'] ?? ''));
            $allowed = ['preview_std', 'preview_op3', 'preview_max'];
        }
        if (!$o) {
            status_header(403);
            exit;
        }
        if (!in_array($f, $allowed, true)) {
            status_header(404);
            exit;
        }
        $path = self::path($o, $f);
        if (!$path || !is_readable($path)) {
            status_header(404);
            exit;
        }
        $mime = preg_match('/\.ps[db]$/i', $path) ? 'image/vnd.adobe.photoshop' : (preg_match('/\.ai$/i', $path) ? 'application/postscript' : (wp_check_filetype($path)['type'] ?: 'application/octet-stream'));
        if ($f === 'source') {
            $_GET['dl'] = 1; // 入稿データは、いつも保存（ダウンロード）にする
        }
        nocache_headers();
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('X-Content-Type-Options: nosniff');
        if (!empty($_GET['dl'])) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if ($f === 'source') {
                $name = self::no($o) . '_入稿データ_' . pathinfo((string) $o['original_name'], PATHINFO_FILENAME) . '.' . $ext;
            } elseif ($f === 'original') {
                $name = self::no($o) . '_元データ_' . pathinfo((string) $o['original_name'], PATHINFO_FILENAME) . '.' . $ext;
            } elseif (strpos($f, 'psd_') === 0) {
                $c = $o['previews'][substr($f, 4)] ?? [];
                $name = self::no($o) . '_PSD_' . mb_substr(self::vlabel($o, substr($f, 4)), 0, 2) . '_' . (int) $o['width'] . 'x' . (int) $o['height'] . 'mm_' . count($c['colors'] ?? []) . '色_階調' . (int) ($c['dither'] ?? 0) . '.' . $ext;
            } else {
                $c = $o['previews'][substr($f, 8)] ?? [];
                $name = self::no($o) . '_変換後_' . mb_substr(self::vlabel($o, substr($f, 8)), 0, 2) . '_' . count($c['colors'] ?? []) . '色_階調' . (int) ($c['dither'] ?? 0) . '.' . $ext;
            }
            $name = str_replace(['"', '\\', '/', "\r", "\n"], '', $name);
            header('Content-Disposition: attachment; filename="' . self::no($o) . '-' . ($f === 'original' ? 'original' : ($f === 'source' ? 'source' : (strpos($f, 'psd_') === 0 ? 'layout' : 'converted'))) . '.' . $ext . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        }
        readfile($path);
        exit;
    }

    /** お客様が PSD・AI で入稿した注文か（元のファイルがサーバーにある）. */
    private static function has_source($o) {
        $p = self::path($o, 'source');
        return $p !== '' && is_readable($p);
    }

    private static function path($o, $f) {
        $dir = self::base_dir() . '/order-' . (int) $o['id'];
        if ($f === 'original') {
            return $dir . '/' . $o['original'];
        }
        if ($f === 'source') {
            return !empty($o['source']) ? $dir . '/' . basename($o['source']) : '';
        }
        if (strpos($f, 'preview_') === 0) {
            return $dir . '/' . $f . '.png';
        }
        if (strpos($f, 'psd_') === 0) {
            $name = $o['previews'][substr($f, 4)]['psd']['file'] ?? '';
            return $name !== '' ? $dir . '/' . basename($name) : '';
        }
        return '';
    }

    /* ---------------------------------------------------- 特許ページ（管理者） */

    private static function admin_convert_url($o) {
        $u = self::patent_page_url();
        return $u ? add_query_arg('cfp_order', (int) $o['id'], $u) : admin_url('admin.php?page=cfp-carpet-orders');
    }

    /** The panel config on the 特許ページ (admins only, with ?cfp_order=). */
    public static function admin_panel_config() {
        if (!current_user_can('manage_options') || empty($_GET['cfp_order'])) {
            return null;
        }
        $o = self::get(absint($_GET['cfp_order']));
        if (!$o) {
            return null;
        }
        return [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce'    => wp_create_nonce('cfp_co_admin'),
            'id'       => (int) $o['id'],
            'no'       => self::no($o),
            'name'     => $o['name'],
            'status'   => self::STATUSES[$o['status']] ?? $o['status'],
            'spec'     => ['material' => $o['material'], 'width' => $o['width'], 'height' => $o['height'], 'region' => $o['region']],
            'original' => self::file_url($o, 'original', false),
            'original_name' => $o['original_name'],
            'reject_comment' => $o['reject_comment'] ?? '',
            'memo'     => $o['memo'],
            'list_url' => admin_url('admin.php?page=cfp-carpet-orders'),
            'sent'     => !empty($o['previews']),
            'max_upload' => (int) wp_max_upload_size(),
            'factory_reply' => !empty($o['factory_reply']) ? $o['factory_reply'] + ['lead' => self::factory_lead($o['factory_reply'])] : null,
        ];
    }

    public function ajax_admin_get() {
        check_ajax_referer('cfp_co_admin', 'nonce');
        if (!current_user_can('manage_options')) {
            self::fail('権限がありません。', 403);
        }
        $o = self::get(absint($_POST['id'] ?? 0));
        if (!$o) {
            self::fail('注文が見つかりません。', 404);
        }
        wp_send_json_success(self::public_view($o));
    }

    /** 特許ページから：3通りのプレビュー（PNG）と使う色を受け取り、お客様へプレビュー付きのメールを送る。 */
    /** 大きなご注文のお問い合わせ先（販売者情報のメール・電話）. */
    private static function contact_text() {
        $s = self::settings();
        $parts = [];
        if (is_email($s['company_email'])) {
            $parts[] = 'メール（' . $s['company_email'] . '）';
        }
        if ($s['company_tel'] !== '') {
            $parts[] = 'お電話（' . $s['company_tel'] . '）';
        }
        return 'お手数ですが、' . ($parts ? implode('または', $parts) : 'お問い合わせ') . 'でご相談ください。';
    }

    /** 入稿の案内：ファイルが大きい・入稿できないときの問い合わせ先（注文ページ・特許ページに表示）. */
    public static function upload_help_text() {
        $s = self::settings();
        $parts = [];
        if (is_email($s['company_email'])) {
            $parts[] = 'メール（' . $s['company_email'] . '）';
        }
        if ($s['company_tel'] !== '') {
            $parts[] = 'お電話（' . $s['company_tel'] . '）';
        }
        return 'ファイルサイズが大きい場合や、入稿できない場合はお問い合わせください' . ($parts ? '（' . implode('または', $parts) . '）' : '') . '。';
    }

    private static function has_psd($o, $k) {
        $p = self::path($o, 'psd_' . $k);
        return $p !== '' && is_readable($p);
    }

    /** 特許ページから、案ごとの実寸PSD（変換画像＋割付）を受け取って保存する（決済後のメールのリンクで渡す）. */
    public function ajax_upload_psd() {
        check_ajax_referer('cfp_co_admin', 'nonce');
        if (!current_user_can('manage_options')) {
            self::fail('権限がありません。', 403);
        }
        $o = self::get(absint($_POST['id'] ?? 0));
        if (!$o) {
            self::fail('注文が見つかりません。', 404);
        }
        if (in_array($o['status'], ['paid', 'cancelled'], true)) {
            self::fail('この注文は ' . self::STATUSES[$o['status']] . ' のため、保存できません。');
        }
        $k = sanitize_key($_POST['case'] ?? '');
        if (!isset(self::VARIANTS[$k]) || empty($o['previews'][$k])) {
            self::fail('案が見つかりません（先にプレビューを送ってください）。');
        }
        // 大きなPSDは、サーバーのアップロードの上限より小さく分けて送られてくる（chunk 番目／chunks 個）
        $chunk = max(0, (int) ($_POST['chunk'] ?? 0));
        $chunks = max(1, min(2000, (int) ($_POST['chunks'] ?? 1)));
        $uid = preg_replace('/[^A-Za-z0-9]/', '', (string) ($_POST['uid'] ?? ''));
        if (strlen($uid) < 8 || strlen($uid) > 32 || $chunk >= $chunks) {
            self::fail('PSDの送り方が正しくありません。');
        }
        $f = $_FILES['psd'] ?? null;
        if (!$f || !empty($f['error']) || !is_uploaded_file($f['tmp_name'])) {
            self::fail('PSDを受け取れませんでした（サーバーのアップロードの上限：' . size_format(wp_max_upload_size()) . '）。');
        }
        $dir = self::order_dir($o['id']);
        $part = $dir . '/psd_' . $k . '_' . $uid . '.part';
        if ($chunk === 0) {
            foreach ((array) glob($dir . '/psd_' . $k . '_*.part') as $p) {
                @unlink($p);
            }
        } elseif (!file_exists($part)) {
            self::fail('PSDの途中のデータが見つかりません。もう一度送ってください。');
        }
        $in = fopen($f['tmp_name'], 'rb');
        $out = fopen($part, $chunk === 0 ? 'wb' : 'ab');
        if (!$in || !$out) {
            self::fail('PSDを保存できませんでした。');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        clearstatcache(true, $part);
        if (filesize($part) > 1024 * 1024 * 1024) {
            @unlink($part);
            self::fail('PSDが大きすぎます（1GBまで）。');
        }
        if ($chunk < $chunks - 1) {
            wp_send_json_success(['partial' => true]);
        }
        $fh = fopen($part, 'rb');
        $sig = $fh ? (string) fread($fh, 6) : '';
        if ($fh) {
            fclose($fh);
        }
        // PSD（版1）か PSB（版2）だけ受け付ける
        if (strlen($sig) < 6 || substr($sig, 0, 4) !== '8BPS' || !in_array(ord($sig[5]), [1, 2], true)) {
            @unlink($part);
            self::fail('PSDのファイルではありません。');
        }
        $ext = ord($sig[5]) === 2 ? 'psb' : 'psd';
        $old = $o['previews'][$k]['psd']['file'] ?? '';
        if ($old !== '' && file_exists($dir . '/' . basename($old))) {
            @unlink($dir . '/' . basename($old));
        }
        $name = 'psd_' . $k . '.' . $ext;
        if (!rename($part, $dir . '/' . $name)) {
            self::fail('PSDを保存できませんでした。');
        }
        // PSDを作ったときの色（実際に使われた色・名前と RGB）と階調表現
        $known = array_merge(array_column(self::PALETTE_FREE, 0), array_column(self::PALETTE_OPT, 0));
        $pc = [];
        foreach ((array) json_decode((string) wp_unslash($_POST['psd_colors'] ?? '[]'), true) as $c) {
            $n = sanitize_text_field($c['name'] ?? '');
            $rgb = array_map('intval', array_slice((array) ($c['rgb'] ?? []), 0, 3));
            if (in_array($n, $known, true) && count($rgb) === 3 && count($pc) < 16) {
                $pc[] = ['name' => $n, 'rgb' => array_map(function ($v) { return max(0, min(255, $v)); }, $rgb)];
            }
        }
        $o['previews'][$k]['psd'] = [
            'file'   => $name,
            'size'   => (int) filesize($dir . '/' . $name),
            'w'      => max(0, (int) ($_POST['w'] ?? 0)),
            'h'      => max(0, (int) ($_POST['h'] ?? 0)),
            'colors' => $pc,
            'dither' => max(0, min(100, (int) ($_POST['psd_dither'] ?? 0))),
            'made'   => current_time('mysql'),
        ];
        self::log($o, 'PSDを仮に保存（' . self::vlabel($o, $k) . '・' . size_format($o['previews'][$k]['psd']['size']) . '）');
        self::save($o);
        wp_send_json_success(['size' => $o['previews'][$k]['psd']['size']]);
    }

    public function ajax_send_previews() {
        check_ajax_referer('cfp_co_admin', 'nonce');
        if (!current_user_can('manage_options')) {
            self::fail('権限がありません。', 403);
        }
        $o = self::get(absint($_POST['id'] ?? 0));
        if (!$o) {
            self::fail('注文が見つかりません。', 404);
        }
        if (in_array($o['status'], ['paid', 'cancelled'], true)) {
            self::fail('この注文は ' . self::STATUSES[$o['status']] . ' のため、送れません。');
        }
        $dir = self::order_dir($o['id']);
        $previews = [];
        foreach (array_keys(self::VARIANTS) as $k) {
            $png = isset($_POST['png_' . $k]) ? (string) wp_unslash($_POST['png_' . $k]) : '';
            if (strpos($png, 'data:image/png;base64,') !== 0) {
                self::fail('プレビュー画像がそろっていません（' . self::VARIANTS[$k] . '）。');
            }
            $bin = base64_decode(substr($png, 22), true);
            if ($bin === false || strlen($bin) > 15 * 1024 * 1024 || substr($bin, 0, 8) !== "\x89PNG\r\n\x1a\n") {
                self::fail('プレビュー画像を読み取れませんでした。');
            }
            $colors = json_decode((string) wp_unslash($_POST['colors_' . $k] ?? '[]'), true);
            if (!is_array($colors) || !$colors || count($colors) > 16) {
                self::fail('使う色を読み取れませんでした。');
            }
            // パレットにある色の名前だけを受け付ける（金額はこの名前で計算する）
            $known = array_merge(array_column(self::PALETTE_FREE, 0), array_column(self::PALETTE_OPT, 0));
            $colors = array_values(array_unique(array_intersect(array_map('sanitize_text_field', $colors), $known)));
            if (!$colors) {
                self::fail('使う色を読み取れませんでした。');
            }
            // 案の名前（手動で色を選んだ案は、色に合わせた名前）。先頭は A案／B案／C案 のまま
            $label = mb_substr(self::text('label_' . $k), 0, 40);
            $head = mb_substr(self::VARIANTS[$k], 0, 3);
            if ($label === '' || mb_substr($label, 0, 3) !== $head) {
                $label = self::VARIANTS[$k];
            }
            file_put_contents($dir . '/preview_' . $k . '.png', $bin);
            $previews[$k] = [
                'colors' => $colors,
                'label'  => $label,
                'dither' => max(0, min(100, (int) self::text('dither_' . $k))),
                'manual' => self::text('manual_' . $k) === '1',
            ];
        }
        $o['previews'] = $previews;
        $o['preview_message'] = self::text('message', true);
        $lead = mb_substr(self::text('lead'), 0, 60);
        $o['lead_time'] = $lead !== '' ? $lead : self::LEAD_DEFAULT;
        $o['dither'] = $previews['std']['dither'];
        $o['status'] = 'previews_sent';
        $o['choice'] = '';
        $o['sent_count'] = (int) ($o['sent_count'] ?? 0) + 1;
        self::log($o, 'プレビューを送信（' . $o['sent_count'] . '回目）');
        self::save($o);
        $lines = [];
        $files = [];
        foreach (array_keys(self::VARIANTS) as $k) {
            $label = self::vlabel($o, $k);
            $p = self::price($o['material'], $o['width'], $o['height'], $o['region'], $previews[$k]['colors']);
            $lines[] = '■ ' . $label . '：' . count($previews[$k]['colors']) . '色'
                . ($p['paid_count'] ? '（有料オプション色 ' . $p['paid_count'] . '色：' . implode('・', $p['paid_colors']) . ($p['free_applied'] ? '・うち' . $p['free_applied'] . '色は面積の特典で無料' : '') . '）' : '（すべて無料色）')
                . "\n　合計 " . number_format($p['total']) . '円（税込・送料込み）';
            $files[] = $dir . '/preview_' . $k . '.png';
        }
        $body = $o['name'] . " 様\n\nご注文ありがとうございます。いただいたデザインを、カーペットで使える色に変換したプレビューをお送りします（添付の画像3枚）。\n"
            . ($o['preview_message'] !== '' ? "\n" . $o['preview_message'] . "\n" : '')
            . "\n" . implode("\n\n", $lines)
            . "\n\n■ 制作納期（出荷日）：お支払い確定後、" . $o['lead_time'] . "で発送します（時期により納期は前後します）。"
            . "\n\n下のページで、ご希望の案を選んでください。案を選ぶと金額が確定し、そのままカードでお支払いいただけます（お支払いの完了で正式なご注文になります）。\nどの案もご希望と違う場合は、同じページの「どれも希望と違う」からご要望をお送りください。担当者が作り直してお送りします。\n\n"
            . self::select_url($o) . "\n\n" . self::spec_lines($o)
            . "\n\n※プレビューは確認用の画像です。実際の製品の色味・質感・見え方とは異なる場合がございます。";
        $ok = self::mail_customer($o, '【ご注文 ' . self::no($o) . '】色の変換プレビューのご確認', $body, $files);
        wp_send_json_success(['sent' => $ok, 'to' => $o['email'], 'select_url' => self::select_url($o)]);
    }

    /* ---------------------------------------------------- 工場の納期回答 */

    /** 工場が納期を回答するページの URL（注文ごとの鍵つき。ログインなしで開ける）. */
    private static function factory_url($o) {
        return add_query_arg(['action' => 'cfp_co_factory', 'id' => (int) $o['id'], 'k' => (string) ($o['factory_key'] ?? '')], admin_url('admin-ajax.php'));
    }

    /** 工場の回答から、プレビューを送るときの「納期・出荷日」の初期値を作る（例：約20営業日（12月5日ごろ出荷））. */
    public static function factory_lead($r) {
        if (empty($r)) {
            return '';
        }
        $s = !empty($r['days']) ? '約' . (int) $r['days'] . '営業日' : '';
        if (!empty($r['date'])) {
            $t = strtotime($r['date']);
            if ($t) {
                $s .= ($s !== '' ? '（' : '') . wp_date('n月j日', $t, new DateTimeZone('UTC')) . 'ごろ出荷' . ($s !== '' ? '）' : '');
            }
        }
        return $s;
    }

    /** 標準の納期（営業日）。工場の回答がないときの出荷予定日に使う. */
    const LEAD_DAYS_DEFAULT = 20;

    /** お支払いの日から、工場の回答の営業日（土日・祝日・年末年始を除く）を数えた出荷予定日. */
    public static function ship_plan($o, $fixed_days = 0) {
        $days = $fixed_days > 0 ? (int) $fixed_days : (int) ($o['factory_reply']['days'] ?? 0);
        $from_reply = !$fixed_days && $days > 0;
        if (!$from_reply) {
            $days = self::LEAD_DAYS_DEFAULT;
        }
        $start = substr((string) ($o['paid_at'] ?? ''), 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            $start = current_time('Y-m-d');
        }
        $d = new DateTime($start, new DateTimeZone('UTC'));
        $n = 0;
        while ($n < $days) {
            $d->modify('+1 day');
            if (self::is_business_day($d)) {
                $n++;
            }
        }
        return ['date' => $d->format('Y-m-d'), 'days' => $days, 'from_reply' => $from_reply];
    }

    /** 出荷予定日を「2026年12月25日（金）」の形に. */
    public static function ship_plan_text($plan) {
        if (empty($plan['date'])) {
            return '';
        }
        $d = new DateTime($plan['date'], new DateTimeZone('UTC'));
        $w = ['日', '月', '火', '水', '木', '金', '土'][(int) $d->format('w')];
        return $d->format('Y年n月j日') . '（' . $w . '）';
    }

    private static function is_business_day(DateTime $d) {
        $w = (int) $d->format('w');
        if ($w === 0 || $w === 6) {
            return false;
        }
        $md = $d->format('m-d');
        if ($md >= '12-29' || $md <= '01-03') { // 年末年始
            return false;
        }
        return !isset(self::jp_holidays((int) $d->format('Y'))[$d->format('Y-m-d')]);
    }

    /** 日本の祝日（振替休日・国民の休日を含む）. */
    private static function jp_holidays($y) {
        static $cache = [];
        if (isset($cache[$y])) {
            return $cache[$y];
        }
        $nth_mon = function ($m, $nth) use ($y) {
            $first = (int) (new DateTime(sprintf('%04d-%02d-01', $y, $m), new DateTimeZone('UTC')))->format('w');
            $day = 1 + ((8 - $first) % 7) + ($nth - 1) * 7;
            return sprintf('%04d-%02d-%02d', $y, $m, $day);
        };
        $spring = (int) floor(20.8431 + 0.242194 * ($y - 1980) - floor(($y - 1980) / 4));
        $autumn = (int) floor(23.2488 + 0.242194 * ($y - 1980) - floor(($y - 1980) / 4));
        $list = [
            "$y-01-01", $nth_mon(1, 2), "$y-02-11", "$y-02-23", sprintf('%04d-03-%02d', $y, $spring),
            "$y-04-29", "$y-05-03", "$y-05-04", "$y-05-05", $nth_mon(7, 3), "$y-08-11",
            $nth_mon(9, 3), sprintf('%04d-09-%02d', $y, $autumn), $nth_mon(10, 2), "$y-11-03", "$y-11-23",
        ];
        $h = array_fill_keys($list, true);
        // 国民の休日（祝日にはさまれた平日）
        foreach (array_keys($h) as $k) {
            $next2 = (new DateTime($k, new DateTimeZone('UTC')))->modify('+2 day')->format('Y-m-d');
            $mid = (new DateTime($k, new DateTimeZone('UTC')))->modify('+1 day');
            if (isset($h[$next2]) && !isset($h[$mid->format('Y-m-d')]) && (int) $mid->format('w') !== 0) {
                $h[$mid->format('Y-m-d')] = true;
            }
        }
        // 振替休日（日曜の祝日の次の、祝日でない日）
        foreach (array_keys($h) as $k) {
            $d = new DateTime($k, new DateTimeZone('UTC'));
            if ((int) $d->format('w') === 0) {
                do {
                    $d->modify('+1 day');
                } while (isset($h[$d->format('Y-m-d')]));
                $h[$d->format('Y-m-d')] = true;
            }
        }
        return $cache[$y] = $h;
    }

    /** ヤマト運輸の荷物の問い合わせページ（送り状番号つき）. */
    private static function tracking_url($no) {
        return 'https://jizen.kuronekoyamato.co.jp/jizen/servlet/crjz.b.NQ0010?id=' . rawurlencode(preg_replace('/\D/', '', (string) $no));
    }

    /** 工場の入力ページ：決済済みの注文の「発送のご連絡」（送り状番号・発送日）. */
    private function factory_ship(&$o, $k) {
        $msg = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!self::rate_ok('factory', 30)) {
                $msg = '<p class="err">しばらく時間をおいてから、もう一度お送りください。</p>';
            } else {
                $no = preg_replace('/[^0-9\-]/', '', (string) wp_unslash($_POST['tracking'] ?? ''));
                $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['ship_date'] ?? '')) ? (string) $_POST['ship_date'] : '';
                $done = !empty($_POST['shipped']);
                if (!$done) {
                    $msg = '<p class="err">「発送しました」にチェックを入れてください。</p>';
                } elseif (strlen(preg_replace('/\D/', '', $no)) < 8) {
                    $msg = '<p class="err">送り状番号（出荷番号）を入れてください。</p>';
                } elseif ($date === '') {
                    $msg = '<p class="err">発送日を入れてください。</p>';
                } else {
                    $prev = $o['shipped'] ?? [];
                    $changed = empty($prev) || ($prev['tracking'] ?? '') !== $no || ($prev['date'] ?? '') !== $date;
                    $o['shipped'] = ['tracking' => $no, 'date' => $date, 'at' => current_time('mysql')];
                    self::log($o, '工場が発送済みを入力（送り状番号 ' . $no . '・発送日 ' . $date . '）');
                    self::save($o);
                    if ($changed) {
                        $fix = !empty($prev);
                        $d = wp_date('Y年n月j日', strtotime($date), new DateTimeZone('UTC'));
                        self::mail_customer($o, '【ご注文 ' . self::no($o) . '】' . ($fix ? '発送のご連絡（送り状番号の訂正）' : '商品を発送しました'), $o['name'] . " 様\n\n"
                            . ($fix ? "先ほどお送りした発送のご連絡の内容に訂正があります。正しくは下記のとおりです。\n\n" : "ご注文のタイルカーペットを発送いたしました。\n\n")
                            . '発送日：' . $d . "\n配送会社：ヤマト運輸\n送り状番号：" . $no . "\n\n▼ お荷物の状況は、こちらで確認できます：\n" . self::tracking_url($no)
                            . "\n※状況が表示されるまで、発送から半日ほどかかることがあります。\n\n" . self::spec_lines($o) . "\nお届け先：" . $o['address']
                            . "\n\n届きましたら、念のため枚数と仕上がりをご確認ください。気になる点がございましたら、このメールにご返信ください。");
                        self::mail_admin($o, '【カーペット注文 ' . self::no($o) . '】工場から発送済みの連絡', "工場が発送済みを入力しました（お客様へ発送のご連絡を送りました）。\n\n発送日：" . $date . "\n送り状番号：" . $no . "\n" . self::tracking_url($no), is_email(self::settings()['factory_email']) ? self::settings()['factory_email'] : '');
                    }
                    $msg = '<p class="ok">発送のご連絡を受け付けました。お客様へお知らせしました。ありがとうございました。</p>';
                }
            }
        }
        $s = $o['shipped'] ?? [];
        $c = $o['previews'][$o['choice']] ?? [];
        $p = self::price($o['material'], $o['width'], $o['height'], $o['region'], []);
        $e = 'esc_html';
        $body = $msg
            . '<table><tr><th>ご注文番号</th><td>' . $e(self::no($o)) . '</td></tr>'
            . '<tr><th>状態</th><td>' . (!empty($s) ? '<b style="color:#1d6b3a">発送済み</b>' : '正式発注（決済完了）') . '</td></tr>'
            . '<tr><th>仕様</th><td>' . $e((self::MATERIALS[$o['material']] ?? '') . '（500×500mm タイル）') . '</td></tr>'
            . '<tr><th>サイズ</th><td>' . $e($o['width'] . '×' . $o['height'] . 'mm（' . $p['area'] . '㎡・' . $p['tiles'] . '枚・' . $p['boxes'] . '箱）') . '</td></tr>'
            . '<tr><th>使う色</th><td>' . $e(implode('、', $c['colors'] ?? [])) . '</td></tr>'
            . '<tr><th>お届け先</th><td>' . $e(self::pref($o['address'])) . '</td></tr></table>'
            . '<h2>発送のご連絡</h2><p class="note">発送したら、送り状番号（出荷番号）を入れて送ってください。お客様へ発送のお知らせが届きます。</p>'
            . '<form method="post">'
            . '<input type="hidden" name="action" value="cfp_co_factory"><input type="hidden" name="id" value="' . (int) $o['id'] . '"><input type="hidden" name="k" value="' . esc_attr($k) . '">'
            . '<label>送り状番号（出荷番号・ヤマト運輸）<input type="text" name="tracking" inputmode="numeric" maxlength="20" required value="' . esc_attr($s['tracking'] ?? '') . '" placeholder="例：1234-5678-9012"></label>'
            . '<label>発送日<input type="date" name="ship_date" required value="' . esc_attr($s['date'] ?? wp_date('Y-m-d')) . '"></label>'
            . '<label class="chk"><input type="checkbox" name="shipped" value="1"' . (!empty($s) ? ' checked' : '') . '> 発送しました</label>'
            . '<button type="submit">' . (!empty($s) ? '内容を訂正して送る' : '発送済みにする') . '</button>'
            . (!empty($s['at']) ? '<p class="note">前回の入力：' . $e($s['at']) . '</p>' : '')
            . '</form>';
        echo self::factory_html('発送のご連絡', $body);
        exit;
    }

    /** 工場の納期回答ページ（表示と保存）。鍵が合うときだけ開ける. */
    public function ajax_factory() {
        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        $o = self::get(absint($_REQUEST['id'] ?? 0));
        $k = (string) ($_REQUEST['k'] ?? '');
        if (!$o || empty($o['factory_key']) || $k === '' || !hash_equals((string) $o['factory_key'], $k)) {
            status_header(403);
            echo self::factory_html('このページは開けません', '<p>メールのリンクが途中で切れているか、古いリンクの可能性があります。お手数ですが、メールにご返信ください。</p>');
            exit;
        }
        if ($o['status'] === 'paid') {
            $this->factory_ship($o, $k); // 決済後は「発送のご連絡」
        }
        if ($o['status'] === 'cancelled') {
            echo self::factory_html('このご注文はキャンセルされました', '<p>ご注文番号 ' . esc_html(self::no($o)) . ' はキャンセルされました。製作の必要はありません。</p>');
            exit;
        }
        $msg = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!self::rate_ok('factory', 30)) {
                $msg = '<p class="err">しばらく時間をおいてから、もう一度お送りください。</p>';
            } else {
                $days = max(0, min(365, (int) ($_POST['days'] ?? 0)));
                $comment = mb_substr(sanitize_textarea_field(wp_unslash($_POST['comment'] ?? '')), 0, 1000);
                if (!$days) {
                    $msg = '<p class="err">製作に必要な日数を入れてください。</p>';
                } else {
                    $o['factory_reply'] = ['days' => $days, 'comment' => $comment, 'at' => current_time('mysql')];
                    self::log($o, '工場から納期の回答（' . self::factory_lead($o['factory_reply']) . '）');
                    self::save($o);
                    self::mail_admin($o, '【カーペット注文 ' . self::no($o) . '】工場から納期の回答', "工場から納期の回答がありました。\n\n"
                        . '製作に必要な日数（正式発注から出荷まで）：' . $days . "営業日\n"
                        . "コメント：\n" . ($comment !== '' ? $comment : '（なし）') . "\n\n"
                        . "特許ページでプレビューを送るとき、納期の欄にこの回答が入ります：\n" . self::admin_convert_url($o)
                        . "\n\n※このメールに返信すると、工場のメールあてに届きます（お客様には届きません）。", is_email(self::settings()['factory_email']) ? self::settings()['factory_email'] : '');
                    $msg = '<p class="ok">ご回答ありがとうございました。内容を変えるときは、もう一度お送りください。</p>';
                }
            }
        }
        $r = $o['factory_reply'] ?? [];
        $p = self::price($o['material'], $o['width'], $o['height'], $o['region'], []);
        $e = 'esc_html';
        $body = $msg
            . '<table><tr><th>ご注文番号</th><td>' . $e(self::no($o)) . '</td></tr>'
            . '<tr><th>仕様</th><td>' . $e((self::MATERIALS[$o['material']] ?? '') . '（500×500mm タイル）') . '</td></tr>'
            . '<tr><th>サイズ</th><td>' . $e($o['width'] . '×' . $o['height'] . 'mm（' . $p['area'] . '㎡・' . $p['tiles'] . '枚・' . $p['boxes'] . '箱）') . '</td></tr>'
            . '<tr><th>お届け先</th><td>' . $e(self::pref($o['address'])) . '</td></tr>'
            . '<tr><th>受付</th><td>' . $e($o['created']) . '</td></tr></table>'
            . '<p class="note">デザインの元画像は、メールに添付しています。色数はまだ確定していません。</p>'
            . '<form method="post">'
            . '<input type="hidden" name="action" value="cfp_co_factory"><input type="hidden" name="id" value="' . (int) $o['id'] . '"><input type="hidden" name="k" value="' . esc_attr($k) . '">'
            . '<label>製作に必要な日数（正式発注から出荷まで）<span><input type="number" name="days" min="0" max="365" inputmode="numeric" required value="' . esc_attr($r['days'] ?? '') . '"> 営業日</span></label>'
            . '<label>コメント（任意）<textarea name="comment" rows="4" maxlength="1000">' . esc_textarea($r['comment'] ?? '') . '</textarea></label>'
            . '<button type="submit">' . (!empty($r) ? '回答を送り直す' : '回答を送る') . '</button>'
            . (!empty($r['at']) ? '<p class="note">前回の回答：' . $e($r['at']) . '</p>' : '')
            . '</form>';
        echo self::factory_html('納期のご回答', $body);
        exit;
    }

    private static function factory_html($title, $body) {
        $s = self::settings();
        return '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html($title . '｜' . $s['company_name']) . '</title>'
            . '<style>body{margin:0;background:#EFEFEF;color:#082A49;font-family:"Hiragino Kaku Gothic ProN","Yu Gothic",Meiryo,sans-serif;line-height:1.8}main{max-width:560px;margin:24px auto;padding:24px 20px;background:#fff;border-radius:16px}h1{font-size:22px;margin:0 0 4px}.by{color:#4A5F76;font-size:13px;margin:0 0 18px}table{width:100%;border-collapse:collapse;margin:0 0 8px;font-size:14px}th,td{text-align:left;padding:8px 6px;border-bottom:1px solid #D5DBE2;vertical-align:top}th{width:7em;color:#4A5F76;font-weight:600}label{display:block;margin:16px 0 0;font-weight:700;font-size:14px}input,textarea{display:block;width:100%;box-sizing:border-box;margin-top:6px;padding:10px 12px;font:inherit;font-size:16px;border:1px solid #D5DBE2;border-radius:10px;background:#F6F7F9}label span{display:flex;align-items:center;gap:8px;font-weight:400}label span input{width:8em;margin:6px 0 0}button{display:block;width:100%;margin:22px 0 0;padding:14px;border:0;border-radius:999px;background:#082A49;color:#fff;font:inherit;font-size:16px;font-weight:700;cursor:pointer}.note{color:#4A5F76;font-size:12.5px}h2{font-size:18px;margin:26px 0 4px}label.chk{display:flex;align-items:center;gap:10px;font-size:16px}label.chk input{width:22px;height:22px;margin:0}.ok{background:#E6F3EA;color:#124D28;padding:10px 12px;border-radius:10px}.err{background:#FBE9EA;color:#7A0D12;padding:10px 12px;border-radius:10px}</style></head>'
            . '<body><main><h1>' . esc_html($title) . '</h1><p class="by">' . esc_html($s['company_name']) . '</p>' . $body . '</main></body></html>';
    }

    /* -------------------------------------------------------------- mail */

    private static function spec_lines($o) {
        $p = self::price($o['material'], $o['width'], $o['height'], $o['region'], []);
        return "ご注文番号：" . self::no($o)
            . "\n仕様：" . (self::MATERIALS[$o['material']] ?? '') . '（500×500mm タイル）'
            . "\nサイズ：" . $o['width'] . '×' . $o['height'] . 'mm（' . $p['area'] . '㎡・' . $p['tiles'] . '枚＝横' . $p['tiles_x'] . '×縦' . $p['tiles_y'] . '・' . $p['boxes'] . '箱）'
            . "\nお届け先地域：" . (self::REGIONS[$o['region']][0] ?? '');
    }

    private static function customer_lines($o) {
        return "お名前：" . $o['name'] . ($o['company'] !== '' ? '（' . $o['company'] . '）' : '')
            . "\n電話：" . $o['tel'] . "\nメール：" . $o['email'] . "\nご住所：" . $o['address']
            . "\n領収書：" . ($o['receipt'] ? '必要' : '不要') . ($o['memo'] !== '' ? "\nご要望：\n" . $o['memo'] : '');
    }

    private static function headers($reply_to = '') {
        $h = ['Content-Type: text/plain; charset=UTF-8'];
        if ($reply_to !== '' && is_email($reply_to)) {
            $h[] = 'Reply-To: ' . $reply_to;
        }
        return $h;
    }

    /** 送ったメールの結果（注文の記録に残す）と、直前の送信エラー. */
    private static $mail_results = [];
    private static $mail_error = '';

    /** wp_mail を送り、結果を覚えておく（失敗したときはエラーの内容も）. */
    private static function send_mail($who, $to, $subject, $body, $headers, $files = []) {
        self::$mail_error = '';
        $ok = false;
        try {
            $ok = wp_mail($to, $subject, $body, $headers, $files);
        } catch (\Throwable $e) {
            self::$mail_error = $e->getMessage();
        }
        self::$mail_results[] = ($ok ? 'メール送信：' : 'メール送信に失敗：') . $who . '（' . (is_array($to) ? implode(',', $to) : $to) . '）' . $subject . ($ok || self::$mail_error === '' ? '' : '／' . self::$mail_error);
        return $ok;
    }

    /** 覚えておいたメールの結果を、注文の記録に移す. */
    private static function flush_mail_log(&$o) {
        foreach (self::$mail_results as $r) {
            self::log($o, $r);
        }
        self::$mail_results = [];
    }

    private static function mail_customer($o, $subject, $body, $files = []) {
        $sign = "\n\n--------------------------------------------------\n" . get_bloginfo('name') . "\n" . home_url('/') . "\nこのメールにご返信いただくと、担当者に届きます。";
        // お客様へは、標準色の色名を「標準色-01」と書く（注文ページの表示と同じ）
        $body = preg_replace('/基本-(\d+)/u', '標準色-$1', $body);
        return self::send_mail('お客様', $o['email'], $subject, $body . $sign, self::headers(self::admin_email()), array_filter($files, 'is_readable'));
    }

    /** 管理者へのメール。返信の宛先はふつうはお客様（$reply_to を渡すとそのアドレス）. */
    private static function mail_admin($o, $subject, $body, $reply_to = null) {
        return self::send_mail('管理者', self::admin_email(), $subject, $body . "\n\n注文の一覧：" . admin_url('admin.php?page=cfp-carpet-orders'), self::headers($reply_to ?? $o['email']));
    }

    private static function mail_received($o) {
        $p = self::price($o['material'], $o['width'], $o['height'], $o['region'], []);
        $body = $o['name'] . " 様\n\n概算納期の確認と印刷イメージのご依頼を受け付けました。ありがとうございます。\n\n担当者が概算の制作納期を確認し、いただいたデザインをカーペットの印刷色に置き換えた印刷イメージ（数案）を作成して、あらためてメールでお送りします。印刷イメージをご確認のうえ、ご希望の案を選んでお支払いいただくと、正式なご注文になります（この時点ではお支払いは発生しません）。\n正確な制作納期（出荷日）は、正式発注後お伝えします。\n\n"
            . self::spec_lines($o)
            . "\n\n概算（オプションカラーを使わない場合）：" . number_format($p['total']) . "円（税込・送料込み）\n※有料のオプションカラーを使う案では、1色につき" . number_format(self::PRICE_PER_COLOR) . "円（税別）が加わります。パレットにない特注カラーは1色" . number_format(self::PRICE_CUSTOM_COLOR) . "円（税別）です。\n\n" . self::customer_lines($o);
        return self::mail_customer($o, '【概算納期確認 ' . self::no($o) . '】概算納期確認・印刷イメージのご依頼を受け付けました', $body);
    }

    private static function mail_admin_new($o) {
        $body = "新ページから、カーペットの概算納期確認・印刷イメージのご依頼がありました。\n\n" . self::spec_lines($o)
            . (self::has_source($o) ? "\n入稿データ：" . $o['original_name'] . '（' . size_format((int) $o['source_size']) . '・お客様のファイルそのまま）' . "\n" . add_query_arg('dl', 1, self::file_url($o, 'source', false)) . "\n（管理者としてログインした状態で開いてください。特許ページでは、入稿データから作った画像で変換します）" : '')
            . "\n\n" . self::customer_lines($o)
            . "\n\n▼ 特許ページで色を変換して、お客様へプレビューを送る：\n" . self::admin_convert_url($o)
            . "\n（管理者としてログインした状態で開いてください）";
        return self::mail_admin($o, '【カーペット注文 ' . self::no($o) . '】新しい概算納期確認・印刷イメージ依頼（プレビューを作成してください）', $body);
    }

    /** 工場へ：inquiry＝発注時の納期確認（元画像を添付）、order＝決済後の正式発注（選んだ案の画像を添付）。 */
    private static function mail_factory(&$o, $kind) {
        $s = self::settings();
        // 工場のメール。予備のアドレス（予備1・予備2）には、決済完了の正式発注のメールだけを送る
        $list = [$s['factory_email']];
        if ($kind !== 'inquiry') {
            $list[] = $s['factory_email2'] ?? '';
            $list[] = $s['factory_email3'] ?? '';
        }
        $to = array_values(array_unique(array_filter($list, 'is_email')));
        if (!$to) {
            self::log($o, '工場のメールアドレスが未設定のため、工場へのメールを送れませんでした');
            return false;
        }
        $who = $s['factory_name'] !== '' ? $s['factory_name'] . " 様\n\n" : '';
        if ($kind === 'inquiry') {
            if (empty($o['factory_key'])) {
                $o['factory_key'] = wp_generate_password(32, false, false);
            }
            $subject = '【納期のご確認】カーペット ' . self::no($o) . '（' . (self::MATERIALS[$o['material']] ?? '') . '・' . $o['width'] . '×' . $o['height'] . 'mm）';
            $body = $who . "いつもお世話になっております。\n下記のカーペットの製作について、納期のご確認をお願いいたします（まだ正式な発注ではありません。色数は確定前です）。\n\n"
                . self::spec_lines($o) . "\nお届け先：" . self::pref($o['address']) . "\n\n" . (self::has_source($o)
                    ? 'デザインは ' . strtoupper((string) pathinfo($o['source'], PATHINFO_EXTENSION)) . ' 形式（' . $o['original_name'] . '・' . size_format((int) $o['source_size']) . "）でご入稿いただきました。確認用に画像にしたもの（" . $o['image_px'][0] . '×' . $o['image_px'][1] . "px）を添付します。" . strtoupper((string) pathinfo($o['source'], PATHINFO_EXTENSION)) . ' のファイルそのものは、正式発注のメールでダウンロードできるようにお送りします。'
                    : 'デザインの元画像を添付します（' . $o['original_name'] . '・' . $o['image_px'][0] . '×' . $o['image_px'][1] . 'px）。')
                . "\n\n▼ 納期のご回答は、こちらのページからお願いいたします（製作に必要な日数）：\n" . self::factory_url($o) . "\n\nこのメールへのご返信でも承ります。";
            $files = [self::path($o, 'original')];
        } else {
            if (empty($o['factory_key'])) {
                $o['factory_key'] = wp_generate_password(32, false, false);
            }
            if (empty($o['ship_plan'])) {
                $o['ship_plan'] = self::ship_plan($o);
            }
            $plan = $o['ship_plan'];
            $paid_day = substr((string) ($o['paid_at'] ?? current_time('mysql')), 0, 10);
            $subject = '【正式発注】カーペット ' . self::no($o) . '（' . (self::MATERIALS[$o['material']] ?? '') . '・' . $o['width'] . '×' . $o['height'] . 'mm）';
            $body = $who . "いつもお世話になっております。\n下記のカーペットを正式に発注いたします。\n\n"
                . self::spec_lines($o) . "\n使う色（" . count($o['previews'][$o['choice']]['colors']) . '色）：' . implode('、', $o['previews'][$o['choice']]['colors'])
                . "\n階調表現（誤差拡散）：" . (int) ($o['previews'][$o['choice']]['dither'] ?? 0) . '%'
                . "\nお届け先：" . self::pref($o['address'])
                . "\n\n出荷予定日：" . self::ship_plan_text($plan) . '（' . ($plan['from_reply'] ? 'ご回答いただいた納期 ' : '標準の納期 ') . (int) $plan['days'] . '営業日を、お支払いの日（' . wp_date('Y年n月j日', strtotime($paid_day . ' 00:00:00 UTC'), new DateTimeZone('UTC')) . '）から数えました。土日・祝日・年末年始は除いています）'
                . "\n\n仕上がりの確認用画像を添付します。元データと変換後データは、下のリンクからダウンロードできます。\n\n" . self::download_lines($o)
                . "\n\n▼ 発送したら、こちらのページから送り状番号（出荷番号）を入れて「発送済み」にしてください（お客様へ発送のお知らせが届きます）：\n" . self::factory_url($o);
            $files = [self::path($o, 'preview_' . $o['choice'])];
        }
        $ok = self::send_mail('工場', $to, $subject, $body . "\n\n" . get_bloginfo('name'), self::headers(self::admin_email()), array_filter($files, 'is_readable'));
        self::log($o, '工場へ' . ($kind === 'inquiry' ? '納期確認' : '正式発注') . 'メール' . ($ok ? 'を送信' : 'の送信に失敗'));
        return $ok;
    }

    /** The prefecture part of an address (the factory does not need the full address before shipping). */
    private static function pref($address) {
        if (preg_match('/^(東京都|北海道|(?:京都|大阪)府|.{2,3}県)/u', $address, $m)) {
            return $m[1];
        }
        return '（ご住所の都道府県を確認できませんでした）';
    }

    /* ------------------------------------------------------------- admin */

    public function admin_menu() {
        add_submenu_page('cad-floor-plan', 'カーペット注文', 'カーペット注文', 'manage_options', 'cfp-carpet-orders', [$this, 'render_admin']);
    }

    public function render_admin() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $s = self::settings();
        $msg = isset($_GET['cfp_co']) ? sanitize_key($_GET['cfp_co']) : '';
        $orders = get_posts(['post_type' => self::POST_TYPE, 'post_status' => 'any', 'numberposts' => 100, 'orderby' => 'ID', 'order' => 'DESC', 'fields' => 'ids']);
        $order_page = self::order_page_url();
        $order_page_id = self::page_id();
        $patent = self::patent_page_url();
        ?>
        <div class="wrap">
            <h1>カーペット注文</h1>
            <?php if ($msg === 'saved') : ?><div class="notice notice-success"><p>保存しました。</p></div>
            <?php $kc = (string) get_transient('cfp_co_keycheck'); delete_transient('cfp_co_keycheck'); if ($kc !== '') : ?><div class="notice <?php echo strpos($kc, 'ok:') === 0 ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html(substr($kc, strpos($kc, ':') + 1)); ?></p></div><?php endif; ?>
            <?php endif; ?>
            <?php if ($msg === 'status') : ?><div class="notice notice-success"><p>状態を変えました。</p></div><?php endif; ?>
            <?php if ($msg === 'resent') : ?><div class="notice notice-success"><p>決済完了のメールを送り直しました。結果は、その注文の「詳細」の記録で確認できます。</p></div><?php endif; ?>
            <?php if ($msg === 'deleted') : ?><div class="notice notice-success"><p>注文を削除しました。</p></div><?php endif; ?>
            <?php if ($msg === 'delete_error') : ?><div class="notice notice-error"><p>注文が見つかりませんでした（すでに削除されている可能性があります）。</p></div><?php endif; ?>
            <?php if ($msg === 'receipt_sent') : ?><div class="notice notice-success"><p>領収書（PDF）をお客様へメールで送りました。</p></div><?php endif; ?>
            <?php if ($msg === 'receipt_failed') : ?><div class="notice notice-error"><p>領収書のメールを送れませんでした（サーバーのメール設定を確認してください）。</p></div><?php endif; ?>
            <?php if ($msg === 'page') : ?><div class="notice notice-success"><p>注文ページ（固定ページ）を用意しました。</p></div><?php endif; ?>
            <?php if ($msg === 'page_error') : ?><div class="notice notice-error"><p>注文ページを作成できませんでした。</p></div><?php endif; ?>
            <h2>ページ</h2>
            <p>公開の注文ページ（新ページ）：
                <?php if ($order_page) : ?>
                    <a href="<?php echo esc_url($order_page); ?>" target="_blank" rel="noopener"><?php echo esc_html(urldecode($order_page)); ?></a>
                    <?php if ($order_page_id) : ?> | <a href="<?php echo esc_url(get_edit_post_link($order_page_id)); ?>">固定ページを編集</a><?php endif; ?>
                <?php else : ?>
                    まだありません。
                <?php endif; ?>
            </p>
            <?php if (!$order_page_id) : ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cfp_co_create_page">
                <?php wp_nonce_field('cfp_co_create_page'); ?>
                <?php submit_button('注文ページ（固定ページ）を作成', 'primary', 'submit', false); ?>
                <p class="description">固定ページ「カーペットのご注文」（URL：<code><?php echo esc_html(home_url('/carpet-order/')); ?></code>）を作って公開します。<code>[<?php echo esc_html(self::SHORTCODE); ?>]</code> を置いた固定ページがすでにあれば、それを使います。</p>
            </form>
            <?php endif; ?>
            <p>色変換の特許ページ（管理者だけ）：<?php echo $patent ? '<a href="' . esc_url($patent) . '" target="_blank" rel="noopener">' . esc_html(urldecode($patent)) . '</a>' : '未作成'; ?></p>

            <h2>注文</h2>
            <table class="widefat striped">
                <thead><tr><th>番号</th><th>受付</th><th>お客様</th><th>仕様</th><th>状態</th><th>選んだ案・金額</th><th>操作</th></tr></thead>
                <tbody>
                <?php if (!$orders) : ?><tr><td colspan="7">まだ注文はありません。</td></tr><?php endif; ?>
                <?php foreach ($orders as $pid) : $o = self::get($pid); if (!$o) { continue; } ?>
                    <tr>
                        <td><strong><?php echo esc_html(self::no($o)); ?></strong></td>
                        <td><?php echo esc_html($o['created']); ?></td>
                        <td><?php echo esc_html($o['name']); ?><br><small><?php echo esc_html($o['email'] . ' / ' . $o['tel']); ?></small></td>
                        <td><?php echo esc_html((self::MATERIALS[$o['material']] ?? '') . ' ' . $o['width'] . '×' . $o['height'] . 'mm・' . (self::REGIONS[$o['region']][0] ?? '')); ?></td>
                        <td><?php echo esc_html(self::STATUSES[$o['status']] ?? $o['status']); ?>
                            <?php if (!empty($o['shipped'])) : ?><br><b style="color:#1d6b3a">発送済み</b><br><small><?php echo esc_html($o['shipped']['date'] . '・送り状 ' . $o['shipped']['tracking']); ?></small><?php elseif ($o['status'] === 'paid') : ?><br><small style="color:#8a5a00">発送待ち</small><?php endif; ?>
                            <?php if (!empty($o['factory_reply'])) : ?><br><small style="color:#1d6b3a">工場の回答：<?php echo esc_html(self::factory_lead($o['factory_reply'])); ?></small><?php elseif (!empty($o['factory_key'])) : ?><br><small style="color:#8a5a00">工場の回答待ち</small><?php endif; ?>
                            <?php if (!empty($o['reject_comment']) && $o['status'] === 'rejected') : ?><br><small>コメント：<?php echo esc_html($o['reject_comment']); ?></small><?php endif; ?></td>
                        <td><?php echo !empty($o['choice']) ? esc_html(self::vlabel($o, $o['choice']) . '・' . number_format((int) $o['amount']) . '円') : '—'; ?>
                            <?php if (!empty($o['charge_id'])) : ?><br><small><?php echo esc_html($o['charge_id']); ?></small><?php endif; ?></td>
                        <td>
                            <?php if (!in_array($o['status'], ['paid', 'cancelled'], true)) : ?><a class="button button-primary" href="<?php echo esc_url(self::admin_convert_url($o)); ?>" target="_blank" rel="noopener">特許ページで変換・送信</a><?php endif; ?>
                            <a class="button" href="<?php echo esc_url(self::file_url($o, 'original', false)); ?>" target="_blank" rel="noopener">元画像</a>
                            <?php if (self::has_source($o)) : ?><a class="button" href="<?php echo esc_url(add_query_arg('dl', 1, self::file_url($o, 'source', false))); ?>">入稿データ（<?php echo esc_html(strtoupper((string) pathinfo($o['source'], PATHINFO_EXTENSION))); ?>）を保存</a><?php endif; ?>
                            <?php if ($o['status'] === 'paid' && !empty($o['choice'])) : ?>
                            <a class="button" href="<?php echo esc_url(add_query_arg('dl', 1, self::file_url($o, 'original', false))); ?>">元データを保存</a>
                            <a class="button" href="<?php echo esc_url(add_query_arg('dl', 1, self::file_url($o, 'preview_' . $o['choice'], false))); ?>">変換後データを保存</a>
                            <?php if (!empty($o['factory_key'])) : ?><a class="button" href="<?php echo esc_url(self::factory_url($o)); ?>" target="_blank" rel="noopener">発送の入力ページ</a><?php endif; ?>
                            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=cfp_co_receipt&do=get&id=' . (int) $o['id']), 'cfp_co_receipt')); ?>">領収書PDF</a>
                            <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=cfp_co_receipt&do=send&id=' . (int) $o['id']), 'cfp_co_receipt')); ?>" onclick="return confirm('お客様へ領収書（PDF）をメールで送りますか？');">領収書を送る</a>
                            <?php if (self::has_psd($o, $o['choice'])) : ?><a class="button" href="<?php echo esc_url(add_query_arg('dl', 1, self::file_url($o, 'psd_' . $o['choice'], false))); ?>">PSDを保存</a><?php endif; ?>
                            <?php endif; ?>
                            <?php if ($o['status'] === 'paid') : ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin:4px 0 0">
                                <input type="hidden" name="action" value="cfp_co_resend_paid"><input type="hidden" name="id" value="<?php echo (int) $o['id']; ?>">
                                <?php wp_nonce_field('cfp_co_resend_' . (int) $o['id']); ?>
                                <button class="button" onclick="return confirm('決済完了のメール（お客様・管理者・工場）を、もう一度送りますか？');">決済完了メールを送り直す</button>
                            </form>
                            <?php endif; ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block;margin:4px 0 0">
                                <input type="hidden" name="action" value="cfp_co_delete"><input type="hidden" name="id" value="<?php echo (int) $o['id']; ?>">
                                <?php wp_nonce_field('cfp_co_delete_' . (int) $o['id']); ?>
                                <button class="button button-link-delete" style="color:#b32d2e;border-color:#b32d2e" onclick="return confirm(<?php echo esc_attr(wp_json_encode(self::no($o) . '（' . $o['name'] . ' 様）の注文を削除しますか？' . "\n" . '元画像・プレビュー・PSD・領収書などのファイルも消え、元に戻せません。' . ($o['status'] === 'paid' ? "\n\n※支払い済みの注文です。返金が必要な場合は、先に PAY.JP の管理画面で返金してください。" : ''))); ?>);">削除</button>
                            </form>
                            <details><summary>詳細</summary>
                                <pre style="white-space:pre-wrap;max-width:420px"><?php echo esc_html(self::customer_lines($o)); ?></pre>
                                <?php foreach ((array) $o['log'] as $l) : ?><div><small><?php echo esc_html($l[0] . ' ' . $l[1]); ?></small></div><?php endforeach; ?>
                                <?php if ($o['status'] !== 'paid') : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:6px">
                                    <input type="hidden" name="action" value="cfp_co_status"><input type="hidden" name="id" value="<?php echo (int) $o['id']; ?>">
                                    <?php wp_nonce_field('cfp_co_status'); ?>
                                    <button class="button" name="to" value="cancelled" onclick="return confirm('この注文をキャンセル扱いにしますか？');">キャンセル扱いにする</button>
                                </form>
                                <?php endif; ?>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2>設定</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="cfp_co_settings">
                <?php wp_nonce_field('cfp_co_settings'); ?>
                <table class="form-table" role="presentation">
                    <tr><th><label for="co-admin">通知を受けるメール（管理者）</label></th><td><input type="email" id="co-admin" name="admin_email" class="regular-text" value="<?php echo esc_attr($s['admin_email']); ?>" placeholder="<?php echo esc_attr(get_option('admin_email')); ?>"><p class="description">空のときはサイトの管理者メールアドレス。お客様への返信先にもなります。</p></td></tr>
                    <tr><th><label for="co-factory">工場のメール</label></th><td><input type="email" id="co-factory" name="factory_email" class="regular-text" value="<?php echo esc_attr($s['factory_email']); ?>"><p class="description">発注ボタンが押されたときに、納期確認のメール（元画像を添付）を送ります。</p></td></tr>
                    <?php foreach ([2, 3] as $fn) : ?>
                    <tr><th><label for="co-factory<?php echo (int) $fn; ?>">工場のメール（予備<?php echo (int) ($fn - 1); ?>）</label></th><td><input type="email" id="co-factory<?php echo (int) $fn; ?>" name="factory_email<?php echo (int) $fn; ?>" class="regular-text" value="<?php echo esc_attr($s['factory_email' . $fn] ?? ''); ?>"><p class="description">入れると、決済が完了したときの工場へのメール（正式発注）を、このアドレスにも同じ内容で送ります（納期のご確認のメールは送りません）。</p></td></tr>
                    <?php endforeach; ?>
                    <tr><th><label for="co-factory-name">工場の宛名</label></th><td><input type="text" id="co-factory-name" name="factory_name" class="regular-text" value="<?php echo esc_attr($s['factory_name']); ?>"></td></tr>
                    <tr><th>シミュレーターのページ</th><td><label><input type="checkbox" name="simulator_public" value="1" <?php checked(!empty($s['simulator_public'])); ?>> 「壁紙・カーペットシミュレーション」（特許ページ）をどなたにも公開する</label><p class="description">外すと管理者だけに表示し、ほかの方には注文ページへの案内を出します。公開中は、色変換のプログラムもページを開いた方が読める状態になります。</p></td></tr>
                    <tr><th>決済完了時</th><td><label><input type="checkbox" name="factory_on_paid" value="1" <?php checked(!empty($s['factory_on_paid'])); ?>> 工場へ正式発注のメールも送る</label></td></tr>
                    <tr><th colspan="2"><h3 style="margin:8px 0 0">販売者情報（注文ページの「会社情報・特定商取引法に基づく表記」）</h3></th></tr>
                    <?php foreach (['company_name' => '販売事業者', 'company_rep' => '代表', 'company_invoice' => '適格請求書発行事業者登録番号', 'company_address' => '所在地', 'company_tel' => '電話', 'company_email' => 'メール', 'company_url' => 'ホームページ'] as $k => $l) : ?>
                    <tr><th><label for="co-<?php echo esc_attr($k); ?>"><?php echo esc_html($l); ?></label></th><td><input type="text" id="co-<?php echo esc_attr($k); ?>" name="<?php echo esc_attr($k); ?>" class="regular-text" value="<?php echo esc_attr($s[$k]); ?>"></td></tr>
                    <?php endforeach; ?>
                    <tr><th>PAY.JP</th><td>
                        <label><input type="radio" name="payjp_mode" value="test" <?php checked($s['payjp_mode'], 'test'); ?>> テスト</label>
                        <label style="margin-left:12px"><input type="radio" name="payjp_mode" value="live" <?php checked($s['payjp_mode'], 'live'); ?>> 本番</label>
                        <p class="description">本番にする前に、テストのカード（4242 4242 4242 4242 など）で一連の流れを確かめてください。</p></td></tr>
                    <?php foreach (['test' => 'テスト', 'live' => '本番'] as $m => $ml) : ?>
                    <tr><th><label for="co-pk-<?php echo esc_attr($m); ?>">公開鍵（<?php echo esc_html($ml); ?>）</label></th><td><input type="text" id="co-pk-<?php echo esc_attr($m); ?>" name="payjp_pk_<?php echo esc_attr($m); ?>" class="regular-text" value="<?php echo esc_attr($s['payjp_pk_' . $m]); ?>" placeholder="pk_<?php echo esc_attr($m); ?>_..."></td></tr>
                    <tr><th><label for="co-sk-<?php echo esc_attr($m); ?>">秘密鍵（<?php echo esc_html($ml); ?>）</label></th><td><input type="password" id="co-sk-<?php echo esc_attr($m); ?>" name="payjp_sk_<?php echo esc_attr($m); ?>" class="regular-text" value="" autocomplete="off" placeholder="<?php echo $s['payjp_sk_' . $m] !== '' ? esc_attr('設定済み（変えるときだけ入力）') : 'sk_' . esc_attr($m) . '_...'; ?>"><p class="description">サーバーにだけ保存し、ページには出しません。</p></td></tr>
                    <?php endforeach; ?>
                </table>
                <?php submit_button('保存'); ?>
            </form>
        </div>
        <?php
    }

    public function handle_settings() {
        if (!current_user_can('manage_options')) {
            wp_die('権限がありません。');
        }
        check_admin_referer('cfp_co_settings');
        $s = self::settings();
        $s['admin_email'] = sanitize_email(wp_unslash($_POST['admin_email'] ?? ''));
        $s['factory_email'] = sanitize_email(wp_unslash($_POST['factory_email'] ?? ''));
        $s['factory_email2'] = sanitize_email(wp_unslash($_POST['factory_email2'] ?? ''));
        $s['factory_email3'] = sanitize_email(wp_unslash($_POST['factory_email3'] ?? ''));
        $s['factory_name'] = sanitize_text_field(wp_unslash($_POST['factory_name'] ?? ''));
        $s['factory_on_paid'] = empty($_POST['factory_on_paid']) ? 0 : 1;
        $s['simulator_public'] = empty($_POST['simulator_public']) ? 0 : 1;
        $s['payjp_mode'] = ($_POST['payjp_mode'] ?? '') === 'live' ? 'live' : 'test';
        foreach (['company_name', 'company_rep', 'company_invoice', 'company_address', 'company_tel'] as $k) {
            $s[$k] = sanitize_text_field(wp_unslash($_POST[$k] ?? ''));
        }
        $s['company_email'] = sanitize_email(wp_unslash($_POST['company_email'] ?? ''));
        $s['company_url'] = esc_url_raw(wp_unslash($_POST['company_url'] ?? ''));
        foreach (['test', 'live'] as $m) {
            $s['payjp_pk_' . $m] = preg_replace('/[^A-Za-z0-9_]/', '', wp_unslash($_POST['payjp_pk_' . $m] ?? ''));
            $sk = preg_replace('/[^A-Za-z0-9_]/', '', wp_unslash($_POST['payjp_sk_' . $m] ?? ''));
            if ($sk !== '') {
                $s['payjp_sk_' . $m] = $sk;
            }
        }
        update_option(self::OPT, $s, false);
        // 使う方の秘密鍵が PAY.JP で使えるかを確かめる（結果を保存後の画面に出す）
        list($vpk, $vsk, $vlive) = self::payjp_keys();
        $mode = $vlive ? '本番' : 'テスト';
        $chk = '';
        if ($vsk !== '') {
            $want = $vlive ? 'sk_live_' : 'sk_test_';
            if (strpos($vsk, $want) !== 0) {
                $chk = 'err:' . $mode . '用の秘密鍵の欄に、' . $want . ' で始まらない鍵が入っています。PAY.JP の' . ($vlive ? '本番' : 'テスト環境') . 'の「API」の画面から、秘密鍵（' . $want . '…）を貼り付けてください。';
            } else {
                $acc = self::payjp('GET', 'accounts');
                $chk = is_wp_error($acc) ? 'err:PAY.JP で' . $mode . '用の秘密鍵を確認できませんでした。' . ((is_array($acc->get_error_data()) && !empty($acc->get_error_data()['admin'])) ? $acc->get_error_data()['admin'] : $acc->get_error_message()) : 'ok:PAY.JP の' . $mode . '用の秘密鍵を確認できました。';
            }
            if ($vpk !== '' && strpos($vpk, $vlive ? 'pk_live_' : 'pk_test_') !== 0) {
                $chk .= '（公開鍵も ' . ($vlive ? 'pk_live_' : 'pk_test_') . ' で始まる鍵か確認してください）';
                $chk = (strpos($chk, 'ok:') === 0 ? 'err:' . substr($chk, 3) : $chk);
            }
        }
        set_transient('cfp_co_keycheck', $chk, 120);
        wp_safe_redirect(admin_url('admin.php?page=cfp-carpet-orders&cfp_co=saved'));
        exit;
    }

    /* ---------------------------------------------------------- 領収書 */

    /** 領収書の宛名（法人名・屋号があればそちら）. */
    private static function receipt_to($o) {
        return ($o['company'] ?? '') !== '' ? $o['company'] : $o['name'];
    }

    /** 領収書（PDF）を作ってサーバーに保存し、ファイルの場所を返す（適格簡易請求書の記載事項を含む）. */
    private static function make_receipt(&$o) {
        if (!class_exists('CFP_Receipt_PDF')) {
            require_once CFP_PLUGIN_DIR . 'includes/class-cfp-receipt-pdf.php';
        }
        $s = self::settings();
        $p = $o['price'];
        $c = $o['previews'][$o['choice']] ?? [];
        $paid_at = strtotime((string) ($o['paid_at'] ?? '')) ?: current_time('timestamp');
        $date = wp_date('Y年n月j日', $paid_at - (int) (get_option('gmt_offset') * HOUR_IN_SECONDS));
        $no = 'R-' . self::no($o);
        $yen = function ($v) { return '¥' . number_format((int) $v); };
        $pdf = new CFP_Receipt_PDF(CFP_PLUGIN_DIR . 'assets/fonts/receipt-gothic.ttf', CFP_PLUGIN_DIR . 'assets/fonts/receipt-seal.ttf');
        $L = 56; $R = CFP_Receipt_PDF::W - 56;

        $pdf->text(CFP_Receipt_PDF::W / 2, 92, 28, '領　収　書', 'center');
        $pdf->line(CFP_Receipt_PDF::W / 2 - 90, 102, CFP_Receipt_PDF::W / 2 + 90, 102, 1.2);
        $pdf->text($R, 132, 10, 'No. ' . $no, 'right');
        $pdf->text($R, 148, 10, '発行日　' . $date, 'right');

        $pdf->text($L, 190, 17, self::receipt_to($o) . '　様');
        $pdf->line($L, 198, $L + 300, 198, 0.8);

        $pdf->rect($L, 222, $R - $L, 62, 0.94, 1.2);
        $pdf->text($L + 18, 259, 13, '金額');
        $pdf->text($R - 70, 263, 26, $yen($p['total']) . '-', 'right');
        $pdf->text($R - 18, 261, 11, '（税込）', 'right');

        $pdf->text($L, 318, 11, '但し　タイルカーペット代として（ご注文番号 ' . self::no($o) . '）');
        $pdf->text($L, 338, 11, '上記の金額を正に領収いたしました。');

        // 内訳
        $y = 378;
        $pdf->rect($L, $y, $R - $L, 22, 0.88, 0);
        $pdf->text($L + 10, $y + 15, 10, '内容');
        $pdf->text($R - 10, $y + 15, 10, '金額', 'right');
        $y += 22;
        $rows = [
            ['タイルカーペット（' . (self::MATERIALS[$o['material']] ?? '') . '・' . $o['width'] . '×' . $o['height'] . 'mm・' . $p['tiles'] . '枚）', $p['base']],
        ];
        if ((int) $p['op'] > 0) {
            $rows[] = ['オプションカラー（有料 ' . ((int) $p['paid_count'] - (int) $p['free_applied']) . '色）', $p['op']];
        }
        $rows[] = ['送料（' . $p['boxes'] . '箱・' . (self::REGIONS[$o['region']][0] ?? '') . '）', $p['shipping']];
        foreach ($rows as $r) {
            $pdf->text($L + 10, $y + 17, 10.5, $r[0]);
            $pdf->text($R - 10, $y + 17, 10.5, $yen($r[1]), 'right');
            $y += 26;
            $pdf->line($L, $y, $R, $y, 0.4, 0.6);
        }
        $taxable = (int) $p['subtotal'] + (int) $p['shipping'];
        foreach ([['10%対象（税抜）', $taxable], ['消費税（10%）', $p['tax']]] as $r) {
            $pdf->text($R - 150, $y + 17, 10.5, $r[0], 'right');
            $pdf->text($R - 10, $y + 17, 10.5, $yen($r[1]), 'right');
            $y += 24;
        }
        $pdf->line($R - 260, $y + 2, $R, $y + 2, 1);
        $pdf->text($R - 150, $y + 22, 12, '合計（税込）', 'right');
        $pdf->text($R - 10, $y + 22, 12, $yen($p['total']), 'right');
        $y += 50;

        // お支払い
        $card = '';
        if (!empty($o['card']['last4'])) {
            $card = '（' . $o['card']['brand'] . ' ****' . $o['card']['last4'] . '）';
        }
        $pdf->text($L, $y, 10, 'お支払い方法：クレジットカード' . $card);
        $pdf->text($L, $y + 16, 10, 'お支払い日：' . $date);
        $pdf->text($L, $y + 32, 9, '※クレジットカードでのお支払いのため、収入印紙は貼付しておりません。', 'left', 0.3);

        // 発行者
        $x = 330; $y = 690;
        $pdf->text($x, $y, 13, $s['company_name']);
        $lines = [];
        if ($s['company_rep'] !== '') {
            $lines[] = '代表　' . $s['company_rep'];
        }
        if ($s['company_address'] !== '') {
            $lines[] = $s['company_address'];
        }
        if ($s['company_tel'] !== '') {
            $lines[] = 'TEL ' . $s['company_tel'];
        }
        if ($s['company_invoice'] !== '') {
            $lines[] = '登録番号 ' . $s['company_invoice'];
        }
        foreach ($lines as $i => $l) {
            $pdf->text($x, $y + 18 + $i * 15, 9.5, $l);
        }
        // 社判（朱色の角印）：上端を会社名の文字の上端にそろえ、会社名の右端に少し重ねて押す。社判の画像（assets/img/seal.bin）があればそれを、なければ文字で描く
        $nw = $pdf->width($s['company_name'], 13);
        $sx = min($x + $nw - 2, CFP_Receipt_PDF::W - 56 - 66);
        if (!$pdf->seal_image(CFP_PLUGIN_DIR . 'assets/img/seal.bin', $sx, $y - 12, 66)) {
            $pdf->seal($sx, $y - 12, 66, self::seal_cols($s['company_name']));
        }

        $path = self::order_dir($o['id']) . '/receipt.pdf';
        file_put_contents($path, $pdf->output('領収書 ' . $no));
        $o['receipt_file'] = 'receipt.pdf';
        $o['receipt_no'] = $no;
        return $path;
    }

    /** 社判の文字の並び（右の列から）：「マッシュオフィス之印」を3列に分ける. */
    private static function seal_cols($name) {
        $chars = preg_split('//u', preg_replace('/\s+/u', '', (string) $name) . '之印', -1, PREG_SPLIT_NO_EMPTY);
        $n = count($chars);
        if ($n <= 4) {
            return [implode('', $chars)];
        }
        $cols = $n <= 8 ? 2 : 3;
        $per = (int) ceil($n / $cols);
        return array_map('implode', array_chunk($chars, $per));
    }

    /** 管理画面：領収書をお客様へメールで送る／保存する. */
    public function handle_receipt() {
        if (!current_user_can('manage_options')) {
            wp_die('権限がありません。');
        }
        check_admin_referer('cfp_co_receipt');
        $o = self::get(absint($_REQUEST['id'] ?? 0));
        if (!$o || $o['status'] !== 'paid') {
            wp_die('支払い済みの注文が見つかりません。');
        }
        $path = self::make_receipt($o);
        self::save($o);
        if (($_REQUEST['do'] ?? '') === 'send') {
            $ok = self::send_receipt($o, $path);
            wp_safe_redirect(admin_url('admin.php?page=cfp-carpet-orders&cfp_co=' . ($ok ? 'receipt_sent' : 'receipt_failed')));
            exit;
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="receipt-' . self::no($o) . '.pdf"; filename*=UTF-8\'\'' . rawurlencode('領収書_' . self::no($o) . '.pdf'));
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    private static function send_receipt(&$o, $path) {
        $ok = self::mail_customer($o, '【ご注文 ' . self::no($o) . '】領収書の送付', $o['name'] . " 様\n\nこのたびはご注文ありがとうございます。\n領収書（PDF）を添付いたします。\n\n領収書番号：" . $o['receipt_no'] . "\n金額：" . number_format((int) $o['price']['total']) . "円（税込）\n\nご不明な点がございましたら、このメールにご返信ください。", [$path]);
        self::log($o, '領収書をメールで送信' . ($ok ? '' : '（失敗）'));
        self::save($o);
        return $ok;
    }

    /** 管理画面：注文を削除する（注文のデータと、元画像・プレビュー・PSD・領収書などのファイル）. */
    public function handle_delete() {
        if (!current_user_can('manage_options')) {
            wp_die('権限がありません。');
        }
        $id = absint($_POST['id'] ?? 0);
        check_admin_referer('cfp_co_delete_' . $id);
        $o = self::get($id);
        if (!$o) {
            wp_safe_redirect(admin_url('admin.php?page=cfp-carpet-orders&cfp_co=delete_error'));
            exit;
        }
        $dir = self::base_dir() . '/order-' . (int) $o['id'];
        if (is_dir($dir)) {
            foreach ((array) glob($dir . '/*') as $f) {
                if (is_string($f) && is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($dir);
        }
        wp_delete_post($o['id'], true);
        wp_safe_redirect(admin_url('admin.php?page=cfp-carpet-orders&cfp_co=deleted'));
        exit;
    }

    public function handle_status() {
        if (!current_user_can('manage_options')) {
            wp_die('権限がありません。');
        }
        check_admin_referer('cfp_co_status');
        $o = self::get(absint($_POST['id'] ?? 0));
        if ($o && ($_POST['to'] ?? '') === 'cancelled' && $o['status'] !== 'paid') {
            $o['status'] = 'cancelled';
            self::log($o, '管理者がキャンセル扱いに');
            self::save($o);
        }
        wp_safe_redirect(admin_url('admin.php?page=cfp-carpet-orders&cfp_co=status'));
        exit;
    }
}
