<?php
/**
 * 管理画面（設定・一括変換・診断）と、メディアライブラリへの表示。
 *
 * @package Kashiwazaki_Next_Gen_Images
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 管理画面のクラス。
 */
final class Kashiwazaki_Next_Gen_Images_Admin {

	const NONCE_ACTION = 'kashiwazaki_next_gen_images_ajax';
	const AJAX_PREFIX  = 'kashiwazaki_next_gen_images_';
	const MENU_TITLE   = 'Kashiwazaki SEO Next-Gen Images';
	const CTKIMG_GUIDE = 'https://tsuyoshikashiwazaki.github.io/wp-plugin-kashiwazaki-seo-next-gen-images/ctkimg.html';
	const CTKIMG_REPO  = 'https://github.com/TsuyoshiKashiwazaki/cli-ctkimg';

	/**
	 * 画像フォルダの .htaccess に書き足す区画の名前（# BEGIN 〜 / # END 〜 の目印）。
	 */
	const HTACCESS_MARKER = 'Kashiwazaki Next-Gen Images';

	/**
	 * 管理画面のフックを登録する。
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'convert', array( __CLASS__, 'ajax_convert' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'job_start', array( __CLASS__, 'ajax_job_start' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'job_tick', array( __CLASS__, 'ajax_job_tick' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'job_stop', array( __CLASS__, 'ajax_job_stop' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'job_status', array( __CLASS__, 'ajax_job_status' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_job_notice' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'mime_test', array( __CLASS__, 'ajax_mime_test' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'mime_fix', array( __CLASS__, 'ajax_mime_fix' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'mime_unfix', array( __CLASS__, 'ajax_mime_unfix' ) );
		add_action( 'wp_ajax_' . self::AJAX_PREFIX . 'engine_test', array( __CLASS__, 'ajax_engine_test' ) );
		add_filter( 'manage_media_columns', array( __CLASS__, 'add_media_column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'render_media_column' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'attachment_fields' ), 10, 2 );
	}

	/**
	 * 管理メニュー（位置 81）。
	 *
	 * @return void
	 */
	public static function register_menu() {
		add_menu_page(
			self::MENU_TITLE,
			self::MENU_TITLE,
			'manage_options',
			KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-images-alt2',
			81
		);
	}

	/**
	 * スクリプトとスタイルを読み込む（必要な画面だけ）。
	 *
	 * @param string $hook 画面のフック名。
	 * @return void
	 */
	public static function enqueue_assets( $hook ) {
		$is_plugin_page = ( 'toplevel_page_' . KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG === $hook );
		$is_media_page  = in_array( $hook, array( 'upload.php', 'post.php', 'post-new.php' ), true );
		$job            = Kashiwazaki_Next_Gen_Images_Job::get();
		// 一括処理が進行中なら、どの管理画面でも進捗を出し、見ている間は処理を進める（停止中は、この画面の中だけに出す）。
		$has_job = $job && 'running' === $job['state'] && current_user_can( 'manage_options' );
		if ( ! $is_plugin_page && ! $is_media_page && ! $has_job ) {
			return;
		}
		// ファイルの更新時刻をバージョンに足す。更新後に、ブラウザが古い CSS / JS を使い続けないため。
		$css_ver = KASHIWAZAKI_NEXT_GEN_IMAGES_VERSION . '.' . (int) @filemtime( KASHIWAZAKI_NEXT_GEN_IMAGES_DIR . 'assets/css/admin.css' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$js_ver  = KASHIWAZAKI_NEXT_GEN_IMAGES_VERSION . '.' . (int) @filemtime( KASHIWAZAKI_NEXT_GEN_IMAGES_DIR . 'assets/js/admin.js' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		wp_enqueue_style( 'kashiwazaki-next-gen-images-admin', KASHIWAZAKI_NEXT_GEN_IMAGES_URL . 'assets/css/admin.css', array(), $css_ver );
		wp_enqueue_script( 'kashiwazaki-next-gen-images-admin', KASHIWAZAKI_NEXT_GEN_IMAGES_URL . 'assets/js/admin.js', array(), $js_ver, true );
		wp_localize_script(
			'kashiwazaki-next-gen-images-admin',
			'kashiwazakiNextGenImages',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'prefix'  => self::AJAX_PREFIX,
				'job'     => $has_job || $is_plugin_page ? Kashiwazaki_Next_Gen_Images_Job::summary( $job ) : null,
				'i18n'    => array(
					'working'       => __( '処理中…', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'serverError'   => __( 'サーバーの応答が不正です（時間切れまたはメモリ不足の可能性）。しばらくしてからもう一度お試しください。', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'start'         => __( '一括変換を開始', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'stop'          => __( '停止', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'stopping'      => __( '停止しています…', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'elapsed'       => __( '経過', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'took'          => __( '所要時間', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'now'           => __( 'いま', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'eta'           => __( '残りの目安: 約 %s 分', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'eta_soon'      => __( '残りの目安: 1 分未満', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'resume'        => __( '続きから再開', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'confirmRemove' => __( '変換済みの WebP / AVIF ファイルを削除します。元の画像は削除されません。\n\nページキャッシュ系のプラグインやサーバーのキャッシュを使っている場合は、削除したあとでキャッシュも消してください（古い表示が残ると、対応ブラウザで画像が表示されなくなります）。\n\nよろしいですか？', 'wp-plugin-kashiwazaki-next-gen-images' ),
					'confirmRestart' => __( '最初からやり直します。よろしいですか？', 'wp-plugin-kashiwazaki-next-gen-images' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* 画面                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * 管理画面のタブ一覧。
	 *
	 * @return array
	 */
	private static function tabs() {
		return array(
			'settings' => __( '設定', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'bulk'     => __( '一括変換', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'status'   => __( '診断', 'wp-plugin-kashiwazaki-next-gen-images' ),
		);
	}

	/**
	 * 管理画面を出力する。
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'この画面を表示する権限がありません。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$tabs = self::tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'settings';
		}

		echo '<div class="wrap kashiwazaki-next-gen-images-wrap">';
		echo '<div class="kashiwazaki-next-gen-images-header"><h1>' . esc_html( self::MENU_TITLE ) . '</h1>';
		echo '<span class="kashiwazaki-next-gen-images-pill">v' . esc_html( KASHIWAZAKI_NEXT_GEN_IMAGES_VERSION ) . '</span>';
		echo '<span class="kashiwazaki-next-gen-images-pill kashiwazaki-next-gen-images-pill-safe"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>' . esc_html__( '元の画像は削除も変更もされません', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span></div>';
		echo '<hr class="wp-header-end">';

		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			$url = add_query_arg(
				array(
					'page' => KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG,
					'tab'  => $slug,
				),
				admin_url( 'admin.php' )
			);
			printf(
				'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
				esc_url( $url ),
				$slug === $tab ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		self::render_conflict_notice();

		if ( 'bulk' === $tab ) {
			self::render_bulk_tab();
		} elseif ( 'status' === $tab ) {
			self::render_status_tab();
		} else {
			self::render_settings_tab();
		}
		echo '</div>';
	}

	/**
	 * ほかの画像最適化プラグインが動いていれば知らせる。
	 *
	 * @return void
	 */
	private static function render_conflict_notice() {
		$found = self::detect_conflicts();
		if ( empty( $found ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( '他の画像最適化・WebP 系プラグインが有効です：', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</strong> ' . esc_html( implode( '、', $found ) ) . '</p>';
		echo '<p>' . esc_html__( '同じ画像を両方が処理しても表示が壊れないようにしてあります（すでに <picture> で包まれた画像は包み直しません。他のプラグインが作った変換ファイルは、上書きも一括削除もしませんが、元画像より新しければそのまま配信に使います。元画像を削除しても、他のプラグインが作った変換ファイルは消さずに残します。消せるのは、このプラグインが作った変換ファイルだけです）。ただし二重の処理は無駄なので、どちらかの WebP 変換・配信を止めることをおすすめします。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p></div>';
	}

	/**
	 * 競合しそうなプラグインを探す。
	 *
	 * @return string[]
	 */
	private static function detect_conflicts() {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$known = array(
			'ewww-image-optimizer/ewww-image-optimizer.php'                   => 'EWWW Image Optimizer',
			'ewww-image-optimizer-cloud/ewww-image-optimizer-cloud.php'       => 'EWWW Image Optimizer Cloud',
			'imagify/imagify.php'                                             => 'Imagify',
			'shortpixel-image-optimiser/wp-shortpixel.php'                    => 'ShortPixel Image Optimizer',
			'webp-express/webp-express.php'                                   => 'WebP Express',
			'webp-converter-for-media/webp-converter-for-media.php'           => 'Converter for Media',
			'optimole-wp/optimole-wp.php'                                     => 'Optimole',
			'wp-smushit/wp-smush.php'                                         => 'Smush',
			'litespeed-cache/litespeed-cache.php'                             => 'LiteSpeed Cache',
			'wp-rocket/wp-rocket.php'                                         => 'WP Rocket',
			'jetpack/jetpack.php'                                             => 'Jetpack',
			'performance-lab/load.php'                                        => 'Performance Lab',
		);
		$found = array();
		foreach ( $known as $file => $name ) {
			if ( is_plugin_active( $file ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * 設定タブ。
	 *
	 * 保存は WordPress の設定 API（options.php）に任せ、ここでは見た目だけを作る。
	 * 区画ごとのカード、スイッチ、スライダー、ツールチップで整理している。
	 *
	 * @return void
	 */
	private static function render_settings_tab() {
		$s             = Kashiwazaki_Next_Gen_Images_Settings::get();
		$support       = Kashiwazaki_Next_Gen_Images_Engine::support();
		$ctkimg_status = Kashiwazaki_Next_Gen_Images_Engine::ctkimg_status();

		self::maybe_auto_mime_test();
		$mime = get_option( Kashiwazaki_Next_Gen_Images_Settings::MIME_OPTION, array() );

		if ( empty( $support['webp'] ) && empty( $support['avif'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( '現在は WebP・AVIF のどちらも作れません。元の画像を表示します。「変換する形式」で ctkimg の利用条件を確認するか、「診断」でサーバーの対応状況を確認してください。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p></div>';
		}
		if ( is_array( $mime ) ) {
			foreach ( array( 'webp', 'avif' ) as $f ) {
				if ( isset( $mime[ $f ] ) && 'ng' === $mime[ $f ] ) {
					echo '<div class="notice notice-error"><p>' . sprintf(
						/* translators: %s: format name */
						esc_html__( '%s の配信テストに失敗したため、安全のためこの形式の表示を止めています。「診断」タブで原因を確認してください。', 'wp-plugin-kashiwazaki-next-gen-images' ),
						esc_html( strtoupper( $f ) )
					) . '</p></div>';
				}
			}
		}

		// 保存後(options.php から settings-updated で戻る)の「設定を保存しました」の通知。add_menu_page の画面では WordPress が自動では出さない(options-general.php の配下の画面だけ)。
		settings_errors();
		echo '<form method="post" action="options.php" class="kashiwazaki-next-gen-images-form">';
		settings_fields( Kashiwazaki_Next_Gen_Images_Settings::GROUP );
		echo '<div class="kashiwazaki-next-gen-images-grid">';

		// 1. 変換する形式。
		self::ui_card_open( __( '変換する形式', 'wp-plugin-kashiwazaki-next-gen-images' ), __( 'どの形式の画像を作るか', 'wp-plugin-kashiwazaki-next-gen-images' ), 'format-image' );
		foreach ( array(
			'webp' => array( 'WebP', __( '多くのブラウザで使える、軽い画像形式です。', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
			'avif' => array( 'AVIF', __( 'WebP よりさらに軽くなります。変換に少し時間がかかります。', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
		) as $f => $info ) {
			$available = ! empty( $support[ $f ] );
			$tip       = $info[1] . ' ' . ( $available ? self::engine_summary( Kashiwazaki_Next_Gen_Images_Engine::engines_for( $f ) ) : __( '今の設定では作れません。下の「ctkimg の入手と設定」で利用条件を確認できます。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
			$badge     = $available
				? '<span class="kashiwazaki-next-gen-images-badge kashiwazaki-next-gen-images-badge-ok">' . esc_html__( '作成できます', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>'
				: '<span class="kashiwazaki-next-gen-images-badge kashiwazaki-next-gen-images-badge-ng">' . esc_html__( '現在は作れません', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';
			self::ui_switch_row( 'enable_' . $f, $info[0], $s[ 'enable_' . $f ], $tip, $badge );
		}
		echo '<p class="kashiwazaki-next-gen-images-hint">' . esc_html__( '表示は AVIF → WebP → 元の画像の順に、ブラウザが使えるものを選びます。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		self::render_ctkimg_entry( $support, $ctkimg_status['configured'] );
		self::ui_card_close();

		// 2. 画質と軽さ。
		self::ui_card_open( __( '画質と軽さ', 'wp-plugin-kashiwazaki-next-gen-images' ), __( '数字が大きいほどきれいで、ファイルも大きくなります', 'wp-plugin-kashiwazaki-next-gen-images' ), 'image-filter' );
		self::ui_range_row( 'webp_quality', __( 'WebP の画質', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['webp_quality'], 1, 100, __( '1〜100。80 前後が目安です。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_range_row( 'avif_quality', __( 'AVIF の画質', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['avif_quality'], 1, 100, __( '1〜100。AVIF は低めの数字でもきれいです。60 前後が目安です。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_switch_row( 'png_lossless', __( 'PNG・GIF は劣化なしで変換', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['png_lossless'], __( 'ロゴ・図・スクリーンショットの文字や線が崩れません。写真の PNG では、あまり軽くならないことがあります。このプラグインは PNG・GIF の AVIF を劣化なしで作れないため、この設定のときは PNG・GIF の AVIF を作らず、WebP だけにします。切り替えたあとは「一括変換」タブで「一括変換を開始」を押すと、すでにある画像にも反映されます（「すべて作り直す」は不要です）。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_switch_row( 'only_if_smaller', __( '軽くならなければ保存しない', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['only_if_smaller'], __( '変換後のファイルが元より大きい・同じなら捨てて、元の画像のまま表示します。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_card_close();

		// 3. 自動変換。
		self::ui_card_open( __( '新しい画像の自動変換', 'wp-plugin-kashiwazaki-next-gen-images' ), __( 'アップロードしたときの動き', 'wp-plugin-kashiwazaki-next-gen-images' ), 'upload' );
		self::ui_switch_row( 'auto_convert', __( 'アップロード時に自動で変換', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['auto_convert'], __( 'オフでも、「一括変換」タブからいつでも変換できます。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_segmented_row(
			'convert_timing',
			__( '変換のタイミング', 'wp-plugin-kashiwazaki-next-gen-images' ),
			$s['convert_timing'],
			array(
				'immediate'  => __( 'アップロード時（おすすめ）', 'wp-plugin-kashiwazaki-next-gen-images' ),
				'background' => __( 'あとで自動', 'wp-plugin-kashiwazaki-next-gen-images' ),
			),
			__( '「アップロード時」は、サーバーの時間制限を超えないよう時間を区切って変換し、終わらなかった分はあとで続けます。「あとで自動」は WP-Cron が変換するので速いですが、WP-Cron が動いている必要があります。', 'wp-plugin-kashiwazaki-next-gen-images' )
		);
		self::ui_card_close();

		// 4. 表示。
		self::ui_card_open( __( 'サイトでの表示', 'wp-plugin-kashiwazaki-next-gen-images' ), __( '変換した画像をどう見せるか', 'wp-plugin-kashiwazaki-next-gen-images' ), 'visibility' );
		self::ui_switch_row( 'delivery_enabled', __( '変換した画像を表示する', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['delivery_enabled'], __( 'オフにすると、変換済みファイルがあっても元の画像のまま表示します。問題の切り分けに使えます。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_segmented_row(
			'delivery_scope',
			__( '切り替える範囲', 'wp-plugin-kashiwazaki-next-gen-images' ),
			$s['delivery_scope'],
			array(
				'content' => __( '記事本文など（おすすめ）', 'wp-plugin-kashiwazaki-next-gen-images' ),
				'page'    => __( 'ページ全体', 'wp-plugin-kashiwazaki-next-gen-images' ),
			),
			__( '「記事本文など」は、記事・アイキャッチ・ウィジェット・画像ブロックが対象で、安全です。「ページ全体」はテーマが直接出す画像も対象ですが、他のプラグインの出力と干渉することがあります。CSS の background-image は、どちらでも対象外です。', 'wp-plugin-kashiwazaki-next-gen-images' )
		);
		self::ui_switch_row( 'delivery_css', __( '表示崩れ防止の CSS を出力', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['delivery_css'], __( '画像のレイアウトが変わらないよう、1 行の CSS を出力します。通常はオンのままにしてください。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_switch_row( 'repair_wrappers', __( '他のプラグインが画像を包み直しても対応', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['repair_wrappers'], __( 'ライトボックスなどが画像を別の要素で包むと、WebP / AVIF が使われず元の画像のままになります。それを自動で直す小さなスクリプトを出力します。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		self::ui_card_close();

		echo '</div>'; // グリッド（上の 4 枚）。

		// 5. 詳細設定（折りたたみ）。
		echo '<details class="kashiwazaki-next-gen-images-card kashiwazaki-next-gen-images-card-wide kashiwazaki-next-gen-images-advanced">';
		echo '<summary><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><span class="kashiwazaki-next-gen-images-card-title">' . esc_html__( '詳細設定', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span><span class="kashiwazaki-next-gen-images-card-sub">' . esc_html__( 'ctkimg の入手と設定・変換エンジン・除外設定など', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span></summary>';
		echo '<div class="kashiwazaki-next-gen-images-card-body">';

		$opt            = Kashiwazaki_Next_Gen_Images_Settings::OPTION;
		$ctkimg_locked  = defined( Kashiwazaki_Next_Gen_Images_Engine::CTKIMG_CONSTANT );
		$ctkimg_allowed = Kashiwazaki_Next_Gen_Images_Settings::can_set_ctkimg_path();
		self::render_ctkimg_guide( ! $ctkimg_locked && $ctkimg_allowed, $ctkimg_status['configured'] );
		self::ui_row_open( 'engine_preference', __( '変換エンジン', 'wp-plugin-kashiwazaki-next-gen-images' ), __( '画像を作る道具です。「自動」なら、使えるものを優先順に使います。指定した道具で失敗したときは、使える別の道具で自動的にやり直します。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		echo '<select id="kashiwazaki-next-gen-images-field-engine_preference" name="' . esc_attr( $opt ) . '[engine_preference]">';
		foreach ( array(
			'auto'    => __( '自動（おすすめ）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'gd'      => 'GD',
			'imagick' => 'Imagick',
			'ctkimg'   => __( 'ctkimg（外部プログラム）', 'wp-plugin-kashiwazaki-next-gen-images' ),
		) as $value => $label ) {
			printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $value ), selected( $s['engine_preference'], $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		self::ui_row_close();

		// ctkimg（外部の WebP・AVIF 変換プログラム）の場所。wp-config.php で指定されているとき・変える権限が無いときは、表示だけにする。
		$ctkimg_value = $ctkimg_locked ? ( $ctkimg_status['configured'] ? (string) constant( Kashiwazaki_Next_Gen_Images_Engine::CTKIMG_CONSTANT ) : '' ) : (string) $s['ctkimg_path'];
		self::ui_row_open( 'ctkimg_path', __( 'ctkimg の場所', 'wp-plugin-kashiwazaki-next-gen-images' ), __( 'WebP・AVIF を作る外部プログラム「ctkimg」の場所です。ctkimg のファイルをサーバーに置き、その場所を入力して保存します。空欄なら使いません（外部のプログラムは実行しません）。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		echo '<div class="kashiwazaki-next-gen-images-pathfield">';
		printf(
			'<input type="text" id="kashiwazaki-next-gen-images-field-ctkimg_path" name="%1$s[ctkimg_path]" value="%2$s" class="large-text code" placeholder="%3$s" spellcheck="false" autocomplete="off" %4$s>',
			esc_attr( $opt ),
			esc_attr( $ctkimg_value ),
			esc_attr( 'Windows' === PHP_OS_FAMILY ? __( '例: C:\\bin\\ctkimg.exe', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( '例: /home/アカウント名/bin/ctkimg', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
			disabled( $ctkimg_locked || ! $ctkimg_allowed, true, false )
		);
		self::render_ctkimg_field_note( $ctkimg_locked, $ctkimg_allowed, $ctkimg_status );
		echo '</div>';
		self::ui_row_close();

		self::ui_range_row( 'max_megapixels', __( '変換する画像の最大サイズ', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['max_megapixels'], 1, 200, __( '単位は百万画素。これを超える巨大な画像は、サーバーのメモリ不足を避けるため変換しません。共用レンタルサーバーでは 30 前後が安全です。', 'wp-plugin-kashiwazaki-next-gen-images' ), __( '小さい', 'wp-plugin-kashiwazaki-next-gen-images' ), __( '大きい', 'wp-plugin-kashiwazaki-next-gen-images' ), ' ' . __( '百万画素', 'wp-plugin-kashiwazaki-next-gen-images' ) );

		self::ui_row_open( '', __( '変換しない画像サイズ', 'wp-plugin-kashiwazaki-next-gen-images' ), __( 'チェックしたサイズは変換しません。通常は何もチェックしなくて構いません。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		echo '<div class="kashiwazaki-next-gen-images-chips">';
		foreach ( Kashiwazaki_Next_Gen_Images_Settings::known_sizes() as $size ) {
			printf(
				'<label class="kashiwazaki-next-gen-images-chip"><input type="checkbox" name="%1$s[exclude_sizes][]" value="%2$s" %3$s><span>%4$s</span></label>',
				esc_attr( $opt ),
				esc_attr( $size ),
				checked( in_array( $size, (array) $s['exclude_sizes'], true ), true, false ),
				esc_html( 'full' === $size ? __( 'フルサイズ', 'wp-plugin-kashiwazaki-next-gen-images' ) : $size )
			);
		}
		echo '</div>';
		self::ui_row_close();

		self::ui_row_open( 'exclude_classes', __( '除外する CSS クラス', 'wp-plugin-kashiwazaki-next-gen-images' ), __( '1 行に 1 つ。このクラスが付いた画像は、元のまま表示します。スライダーなど、画像の親要素を JavaScript で探すものに不具合が出たときに使います。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		printf( '<textarea id="kashiwazaki-next-gen-images-field-exclude_classes" name="%1$s[exclude_classes]" rows="3" class="large-text code">%2$s</textarea>', esc_attr( $opt ), esc_textarea( $s['exclude_classes'] ) );
		self::ui_row_close();

		self::ui_row_open( 'exclude_urls', __( '除外する画像 URL', 'wp-plugin-kashiwazaki-next-gen-images' ), __( '1 行に 1 つ。画像の URL にこの文字列が含まれていたら、元のまま表示します（例: /logo/）。', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		printf( '<textarea id="kashiwazaki-next-gen-images-field-exclude_urls" name="%1$s[exclude_urls]" rows="3" class="large-text code">%2$s</textarea>', esc_attr( $opt ), esc_textarea( $s['exclude_urls'] ) );
		self::ui_row_close();

		self::ui_switch_row( 'delete_on_uninstall', __( 'プラグイン削除時に変換ファイルも削除', 'wp-plugin-kashiwazaki-next-gen-images' ), $s['delete_on_uninstall'], __( '削除されるのは、このプラグインが作った WebP / AVIF だけです。元の画像は削除されません。', 'wp-plugin-kashiwazaki-next-gen-images' ) );

		echo '</div></details>';

		echo '<div class="kashiwazaki-next-gen-images-savebar">';
		submit_button( __( '変更を保存', 'wp-plugin-kashiwazaki-next-gen-images' ), 'primary large', 'submit', false );
		echo '<span class="kashiwazaki-next-gen-images-savebar-note">' . esc_html__( '元の画像は、どの設定でも削除・変更されません。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';
		echo '</div>';
		echo '</form>';
	}

	/**
	 * カードの開始（見出し付きの区画）。
	 *
	 * @param string $title 見出し。
	 * @param string $sub   見出しの補足（1 行）。
	 * @param string $icon  Dashicons の名前（dashicons- を除いたもの）。
	 * @return void
	 */
	private static function ui_card_open( $title, $sub, $icon ) {
		echo '<section class="kashiwazaki-next-gen-images-card"><header class="kashiwazaki-next-gen-images-card-head">';
		echo '<span class="dashicons dashicons-' . esc_attr( $icon ) . '" aria-hidden="true"></span>';
		echo '<div><h2 class="kashiwazaki-next-gen-images-card-title">' . esc_html( $title ) . '</h2><p class="kashiwazaki-next-gen-images-card-sub">' . esc_html( $sub ) . '</p></div>';
		echo '</header><div class="kashiwazaki-next-gen-images-card-body">';
	}

	/**
	 * カードの終了。
	 *
	 * @return void
	 */
	private static function ui_card_close() {
		echo '</div></section>';
	}

	/**
	 * ツールチップ付きの「？」ボタン。
	 *
	 * 参照: WAI-ARIA Authoring Practices「Tooltip」。role=tooltip、トリガーから aria-describedby で参照、
	 * ホバーとフォーカスで表示、Esc で閉じる。ツールチップ自体はフォーカスを受けない。
	 *
	 * @param string $id   ツールチップの id。
	 * @param string $text 説明。
	 * @return string HTML（エスケープ済み）。
	 */
	private static function ui_tip( $id, $text ) {
		return '<span class="kashiwazaki-next-gen-images-tip"><button type="button" class="kashiwazaki-next-gen-images-tip-button" aria-describedby="' . esc_attr( $id ) . '" aria-label="' . esc_attr__( '説明を表示', 'wp-plugin-kashiwazaki-next-gen-images' ) . '">?</button><span role="tooltip" id="' . esc_attr( $id ) . '" class="kashiwazaki-next-gen-images-tip-text">' . esc_html( $text ) . '</span></span>';
	}

	/**
	 * 1 項目の行の開始（左にラベルと「？」、右に入力）。
	 *
	 * @param string $key   入力の項目名（ラベルの for 用。無ければ空）。
	 * @param string $label ラベル。
	 * @param string $tip   ツールチップの説明（空なら出さない）。
	 * @return void
	 */
	private static function ui_row_open( $key, $label, $tip = '' ) {
		$id = 'kashiwazaki-next-gen-images-field-' . $key;
		echo '<div class="kashiwazaki-next-gen-images-row"><div class="kashiwazaki-next-gen-images-row-label">';
		if ( '' !== $key ) {
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		} else {
			echo '<span class="kashiwazaki-next-gen-images-label-text">' . esc_html( $label ) . '</span>';
		}
		if ( '' !== $tip ) {
			echo self::ui_tip( 'kashiwazaki-next-gen-images-tip-' . ( '' !== $key ? $key : sanitize_title( $label ) ), $tip ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ui_tip() 内でエスケープ済み。
		}
		echo '</div><div class="kashiwazaki-next-gen-images-row-control">';
	}

	/**
	 * 行の終了。
	 *
	 * @return void
	 */
	private static function ui_row_close() {
		echo '</div></div>';
	}

	/**
	 * オン・オフのスイッチの行。
	 *
	 * @param string $key   設定のキー。
	 * @param string $label ラベル。
	 * @param mixed  $value 現在の値。
	 * @param string $tip   ツールチップの説明。
	 * @param string $extra スイッチの横に出す HTML（エスケープ済みのもの）。
	 * @return void
	 */
	private static function ui_switch_row( $key, $label, $value, $tip, $extra = '' ) {
		$id = 'kashiwazaki-next-gen-images-field-' . $key;
		self::ui_row_open( $key, $label, $tip );
		if ( '' !== $extra ) {
			echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 呼び出し元でエスケープ済み。
		}
		printf(
			'<label class="kashiwazaki-next-gen-images-switch"><input type="checkbox" id="%1$s" name="%2$s[%3$s]" value="1" %4$s><span class="kashiwazaki-next-gen-images-switch-track" aria-hidden="true"></span></label>',
			esc_attr( $id ),
			esc_attr( Kashiwazaki_Next_Gen_Images_Settings::OPTION ),
			esc_attr( $key ),
			checked( ! empty( $value ), true, false )
		);
		self::ui_row_close();
	}

	/**
	 * スライダー（ボリュームバー）の行。現在値を横に表示する。
	 *
	 * @param string $key    設定のキー。
	 * @param string $label  ラベル。
	 * @param int    $value  現在の値。
	 * @param int    $min    最小。
	 * @param int    $max    最大。
	 * @param string $tip    ツールチップの説明。
	 * @param string $low    左端の説明。
	 * @param string $high   右端の説明。
	 * @param string $suffix 値のあとに付ける単位。
	 * @return void
	 */
	private static function ui_range_row( $key, $label, $value, $min, $max, $tip, $low = '', $high = '', $suffix = '' ) {
		$id   = 'kashiwazaki-next-gen-images-field-' . $key;
		$low  = ( '' === $low ) ? __( '軽い', 'wp-plugin-kashiwazaki-next-gen-images' ) : $low;
		$high = ( '' === $high ) ? __( 'きれい', 'wp-plugin-kashiwazaki-next-gen-images' ) : $high;
		self::ui_row_open( $key, $label, $tip );
		printf(
			'<div class="kashiwazaki-next-gen-images-range"><input type="range" id="%1$s" name="%2$s[%3$s]" min="%4$d" max="%5$d" step="1" value="%6$d"><output for="%1$s" data-suffix="%7$s">%6$d%7$s</output></div><div class="kashiwazaki-next-gen-images-range-scale"><span>%8$s</span><span>%9$s</span></div>',
			esc_attr( $id ),
			esc_attr( Kashiwazaki_Next_Gen_Images_Settings::OPTION ),
			esc_attr( $key ),
			(int) $min,
			(int) $max,
			(int) $value,
			esc_attr( $suffix ),
			esc_html( $low ),
			esc_html( $high )
		);
		self::ui_row_close();
	}

	/**
	 * 2〜3 択のボタン風の選択（ラジオボタン）の行。
	 *
	 * @param string $key     設定のキー。
	 * @param string $label   ラベル。
	 * @param string $value   現在の値。
	 * @param array  $choices 値 => 表示名。
	 * @param string $tip     ツールチップの説明。
	 * @return void
	 */
	private static function ui_segmented_row( $key, $label, $value, array $choices, $tip ) {
		self::ui_row_open( '', $label, $tip );
		echo '<div class="kashiwazaki-next-gen-images-segmented" role="radiogroup" aria-label="' . esc_attr( $label ) . '">';
		foreach ( $choices as $choice => $text ) {
			printf(
				'<label><input type="radio" name="%1$s[%2$s]" value="%3$s" %4$s><span>%5$s</span></label>',
				esc_attr( Kashiwazaki_Next_Gen_Images_Settings::OPTION ),
				esc_attr( $key ),
				esc_attr( $choice ),
				checked( $value, $choice, false ),
				esc_html( $text )
			);
		}
		echo '</div>';
		self::ui_row_close();
	}

	/**
	 * 「どの道具で作るか」を、初めて見る人にも分かる文章にする。
	 *
	 * @param string[] $engines 使えるエンジン（使う順）。
	 * @return string
	 */
	private static function engine_summary( array $engines ) {
		$engines = array_values( $engines );
		if ( empty( $engines ) ) {
			return '';
		}
		return sprintf(
			/* translators: %s: available engines in order of preference. */
			__( '変換を試す順番：%s', 'wp-plugin-kashiwazaki-next-gen-images' ),
			implode( ' → ', array_map( array( __CLASS__, 'engine_label' ), $engines ) )
		);
	}

	/**
	 * エンジン名の表示。
	 *
	 * @param string $engine エンジンの内部名。
	 * @return string
	 */
	private static function engine_label( $engine ) {
		if ( 'ctkimg' === $engine ) {
			return 'ctkimg';
		}
		return ( 'imagick' === $engine ) ? 'Imagick' : 'GD';
	}

	/** プラグイン一覧・設定・診断から、画面写真付きの手順を直接開く。 */
	public static function ctkimg_guide_link() {
		return '<a href="' . esc_url( self::CTKIMG_GUIDE ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'ctkimg 図解マニュアル（別タブ）', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a>';
	}

	/** 設定と診断で、未設定・利用不可・一部だけ成功を区別する。 */
	private static function render_ctkimg_entry( array $support, $configured, $diagnosis = false ) {
		$settings = admin_url( 'admin.php?page=' . KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG );
		$target   = ( $diagnosis ? $settings : '' ) . '#kashiwazaki-next-gen-images-ctkimg';
		$missing  = array();
		$results  = array();
		foreach ( array( 'webp' => 'WebP', 'avif' => 'AVIF' ) as $format => $name ) {
			if ( empty( $support[ $format ] ) ) {
				$missing[] = $name;
			}
			$results[] = $name . ' ' . ( in_array( 'ctkimg', $support[ $format ], true ) ? __( '○ 利用可', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( '× 利用不可', 'wp-plugin-kashiwazaki-next-gen-images' ) );
		}
		echo '<div class="kashiwazaki-next-gen-images-ctkimg-entry">';
		if ( ! $configured ) {
			$blocked = Kashiwazaki_Next_Gen_Images_Engine::ctkimg_requirement_error();
			if ( defined( Kashiwazaki_Next_Gen_Images_Engine::CTKIMG_CONSTANT ) ) {
				$message = __( 'サーバー側の設定で ctkimg が無効になっています。', 'wp-plugin-kashiwazaki-next-gen-images' );
			} elseif ( $blocked ) {
				$message = self::ctkimg_error( $blocked );
			} elseif ( ! $missing ) {
				$message = __( 'WebP・AVIF ともに作れるので、ctkimg の追加は任意です。', 'wp-plugin-kashiwazaki-next-gen-images' );
			} elseif ( ! Kashiwazaki_Next_Gen_Images_Settings::can_set_ctkimg_path() ) {
				$message = __( 'ctkimg の追加は、プラグインをインストールできる管理者にご相談ください。', 'wp-plugin-kashiwazaki-next-gen-images' );
			} else {
				/* translators: %s: formats unavailable with the current engines. */
				$message = sprintf( __( '%s を作りたい場合は、サーバーに画像変換ツール ctkimg を追加する方法があります。', 'wp-plugin-kashiwazaki-next-gen-images' ), implode( '・', $missing ) );
			}
			echo '<p>' . esc_html( $message ) . '</p>';
		} elseif ( ! $diagnosis ) {
			echo '<p><strong>' . esc_html__( 'ctkimg の動作確認', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</strong>　' . esc_html( implode( ' ／ ', $results ) ) . '</p>';
		}
		echo '<a class="button" href="' . esc_url( $target ) . '">' . esc_html__( 'ctkimg の入手と設定', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a> ';
		echo self::ctkimg_guide_link(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- リンク生成時にエスケープ済み。
		if ( ! $diagnosis ) {
			echo '<a href="' . esc_url( add_query_arg( 'tab', 'status', $settings ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( '診断を見る（別タブ）', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a>';
		}
		echo '</div>';
	}

	/** OS と CPU が一致した配布物だけを候補にする。ダウンロードは利用者が行う。 */
	private static function render_ctkimg_downloads() {
		$packages = array(
			'linux-x86_64'   => 'Linux x86_64',
			'windows-x86_64' => 'Windows x64',
			'macos-arm64'    => __( 'macOS 13 以降（Apple Silicon）', 'wp-plugin-kashiwazaki-next-gen-images' ),
		);
		$cpu = Kashiwazaki_Next_Gen_Images_Engine::server_cpu();
		$key = '';
		if ( in_array( $cpu, array( 'x86_64', 'amd64' ), true ) && in_array( PHP_OS_FAMILY, array( 'Linux', 'Windows' ), true ) ) {
			$key = strtolower( PHP_OS_FAMILY ) . '-x86_64';
		} elseif ( 'Darwin' === PHP_OS_FAMILY && in_array( $cpu, array( 'arm64', 'aarch64' ), true ) ) {
			$key = 'macos-arm64';
		}
		// 番号を固定せず、いつも最新の配布物を指す。
		$base = self::CTKIMG_REPO . '/releases/latest/download/';
		?>
		<p><strong><?php esc_html_e( 'パソコンではなく、WordPress が動くサーバーに合わせて選びます。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></strong>
			<?php esc_html_e( 'ビルドや SSH 操作は不要です。PHP からの外部プログラム実行と、作業用フォルダでのハードリンクが許可されているか、サーバー会社に確認してください。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
		<?php if ( '' === $key ) : ?>
			<p><?php esc_html_e( 'このサーバーに合う ZIP を特定できません。OS と CPU を確認し、下の一覧に該当しない場合はダウンロードしないでください。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
		<?php endif; ?>
		<ul class="kashiwazaki-next-gen-images-downloads">
			<?php foreach ( $packages as $id => $label ) : ?>
				<li>
					<a class="button<?php echo $key === $id ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $base . 'ctkimg-' . $id . '.zip' ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $label . ' ZIP' ); ?></a>
					<?php if ( $key === $id ) : ?><strong><?php esc_html_e( 'このサーバーの候補', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></strong><?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<p class="description"><?php esc_html_e( 'macOS は実機未確認で、Apple の Developer ID 署名・公証はありません。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?><br>
			<a href="<?php echo esc_url( self::CTKIMG_REPO . '/releases/latest' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'GitHub: ctkimg の配布ページ（最新版）', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></a> ·
			<a href="<?php echo esc_url( $base . 'SHA256SUMS.txt' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'ファイルの照合用（SHA-256）', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></a>
		</p>
		<?php
	}

	/** 設定タブの案内。 */
	private static function render_ctkimg_guide( $editable, $configured ) {
		$blocked = Kashiwazaki_Next_Gen_Images_Engine::ctkimg_requirement_error();
		?>
		<section class="kashiwazaki-next-gen-images-ctkimg" id="kashiwazaki-next-gen-images-ctkimg" tabindex="-1">
			<h3><?php esc_html_e( 'ctkimg の入手と設定', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></h3>
			<p><?php esc_html_e( 'ctkimg はサーバー内で画像を変換します。例えば、GD で WebP しか作れないときに、AVIF を ctkimg で作れます。画像を外部に送りません。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
			<?php if ( $editable && $configured ) : ?>
				<p><?php esc_html_e( 'すでに場所が指定されています。使うのをやめる場合は、「ctkimg の場所」を空欄にして保存してください。作成済みの画像は残ります。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
			<?php endif; ?>
			<?php if ( ! $editable ) : ?>
				<p><?php esc_html_e( 'この画面では場所を変更できません。下の「ctkimg の場所」で理由を確認し、サイトの管理者にご相談ください。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
			<?php elseif ( $blocked ) : ?>
				<p><strong><?php echo esc_html( self::ctkimg_error( $blocked ) ); ?></strong> <?php esc_html_e( 'ダウンロードの前に、サーバー会社に利用条件をご確認ください。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
			<?php else : ?>
				<?php self::render_ctkimg_downloads(); ?>
				<ol>
					<li><?php esc_html_e( 'パソコンで ZIP を解凍します。「プラグインを追加」にはアップロードしません。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></li>
					<li><?php esc_html_e( 'サーバーのファイルマネージャーか SFTP で、公開フォルダの外に専用の bin フォルダを作り、ctkimg（Windows は ctkimg.exe）だけを置きます。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></li>
					<li><?php esc_html_e( 'PHP から実行できる権限にします。Linux で PHP が所有者として動く場合、専用フォルダとファイルの権限は 700 にします。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></li>
					<li><?php esc_html_e( '下の「ctkimg の場所」にファイル名まで含むサーバー上の絶対パスを入力し、「変更を保存」を押します。「診断」で使いたい形式が「○ 利用可」なら準備完了です。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></li>
				</ol>
			<?php endif; ?>
			<p><?php esc_html_e( '「自動」は形式ごとに Imagick → GD → ctkimg の順で試します。ctkimg を先に試すには、変換エンジンで「ctkimg（外部プログラム）」を選びます。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
			<p><?php esc_html_e( '使いたい形式は「変換する形式」でオンにしてください。既存の画像は保存だけでは変わりません。まずメディアライブラリで JPEG を 1 枚試してください。', 'wp-plugin-kashiwazaki-next-gen-images' ); ?></p>
			<?php echo self::ctkimg_guide_link(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- リンク生成時にエスケープ済み。 ?>
		</section>
		<?php
	}

	/** 設定タブの「ctkimg の場所」の欄の下に出す説明（いまの状態と、入力できない理由）。
	 *
	 * @param bool  $locked  wp-config.php で指定されているか（そのときは、この欄では変えられない）。
	 * @param bool  $allowed いまの利用者が、この欄を変えられるか。
	 * @param array $status  Engine::ctkimg_status() の結果。
	 * @return void
	 */
	private static function render_ctkimg_field_note( $locked, $allowed, array $status ) {
		$lines = array();
		if ( $locked ) {
			$lines[] = $status['configured']
				? __( 'サーバー側で指定済みのため、ここでは変更できません。', 'wp-plugin-kashiwazaki-next-gen-images' )
				: __( 'サーバー側で ctkimg を使わない設定になっています。', 'wp-plugin-kashiwazaki-next-gen-images' );
		} elseif ( ! $allowed ) {
			$lines[] = __( 'この欄を変更できるのは、プラグインをインストールできる管理者だけです。', 'wp-plugin-kashiwazaki-next-gen-images' );
		}

		$state = '';
		if ( $status['configured'] ) {
			// 動作確認（試しの変換）の結果まで見て、使えるかどうかを出す。
			$info  = Kashiwazaki_Next_Gen_Images_Engine::library_info();
			$tests = Kashiwazaki_Next_Gen_Images_Engine::test_results();
			$note  = self::ctkimg_note( $info, $tests );
			$webp  = ! empty( $tests['ctkimg']['webp'] );
			$avif  = ! empty( $tests['ctkimg']['avif'] );
			if ( $info['ctkimg_usable'] && ( $webp || $avif ) ) {
				$label = $webp && $avif ? __( 'WebP・AVIF 利用可', 'wp-plugin-kashiwazaki-next-gen-images' ) : ( $webp ? __( 'WebP のみ利用可', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( 'AVIF のみ利用可', 'wp-plugin-kashiwazaki-next-gen-images' ) );
				$state = '<span class="kashiwazaki-next-gen-images-badge kashiwazaki-next-gen-images-badge-ok">' . esc_html( $label ) . '</span> ' . esc_html( $note );
			} else {
				$state = '<span class="kashiwazaki-next-gen-images-badge kashiwazaki-next-gen-images-badge-ng">' . esc_html__( '使えません', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span> ' . esc_html( preg_replace( '/^使えません[:：。]\s*/u', '', $note ) );
			}
		} elseif ( ! $locked && $allowed ) {
			$lines[] = __( 'URL やパソコンの保存先ではなく、サーバー上の場所を入力します。空欄なら ctkimg は動きません。', 'wp-plugin-kashiwazaki-next-gen-images' );
		}

		if ( '' !== $state ) {
			echo '<p class="kashiwazaki-next-gen-images-hint">' . $state . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 上でエスケープ済み。
		}
		foreach ( $lines as $line ) {
			echo '<p class="kashiwazaki-next-gen-images-hint">' . esc_html( $line ) . '</p>';
		}
	}

	/**
	 * 診断タブに出す、ctkimg（外部の WebP・AVIF 変換プログラム）の状態の説明。
	 *
	 * @param array $info  Engine::library_info() の結果。
	 * @param array $tests Engine::test_results() の結果。
	 * @return string
	 */
	private static function ctkimg_note( array $info, array $tests ) {
		if ( empty( $info['ctkimg_configured'] ) ) {
			return __( '未設定（WebP・AVIF 用の外部プログラムです）', 'wp-plugin-kashiwazaki-next-gen-images' );
		}
		if ( ! empty( $info['ctkimg_usable'] ) ) {
			if ( empty( $tests['ctkimg']['webp'] ) && empty( $tests['ctkimg']['avif'] ) ) {
				return __( '試しの変換に失敗しました。サーバーの OS・CPU に合うファイルか、作業用フォルダで書き込みとハードリンクが許可されているかを確認してください。', 'wp-plugin-kashiwazaki-next-gen-images' );
			}
			return ( isset( $info['ctkimg_version'] ) && '' !== $info['ctkimg_version'] ) ? $info['ctkimg_version'] : __( '設定済み', 'wp-plugin-kashiwazaki-next-gen-images' );
		}
		return self::ctkimg_error( $info['ctkimg_reason'] );
	}

	/** 場所の入力前と入力後で同じ対処方法を案内する。 */
	private static function ctkimg_error( $reason ) {
		$reasons = array(
			'not_absolute'       => __( '使えません: 場所はサーバー上の絶対パスで指定してください。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'php'                => __( '使えません: PHP 7.4 以上が必要です。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'not_found'          => __( '使えません: 指定した場所にファイルがありません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'not_ctkimg_name'     => __( '使えません: ファイル名が「ctkimg」で始まるファイルを指定してください。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'not_executable'     => __( '使えません: ファイルを実行できません。実行権限を確認してください。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'unsafe_permissions' => __( '使えません: 所有者以外が書き換えられる状態です。ファイルと、それを置いたフォルダの権限を 755 か 700 にしてください。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'proc_open'          => __( 'ctkimg を使うには、PHP で外部プログラムを起動・管理する機能が必要です。このサーバーでは一部または全部が無効です。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'gd_missing'         => __( 'ctkimg を使うには、画像の読み込みと PNG の書き出しに対応した GD が必要です。', 'wp-plugin-kashiwazaki-next-gen-images' ),
		);
		return isset( $reasons[ $reason ] ) ? $reasons[ $reason ] : __( '使えません。', 'wp-plugin-kashiwazaki-next-gen-images' );
	}

	/**
	 * 一括変換タブ。
	 *
	 * 進み具合はサーバーに保存されているので、別のページへ移って戻っても、同じ進捗バーが出る。
	 *
	 * @return void
	 */
	private static function render_bulk_tab() {
		$stats   = Kashiwazaki_Next_Gen_Images_Converter::stats();
		$formats = Kashiwazaki_Next_Gen_Images_Converter::active_formats();
		$job     = Kashiwazaki_Next_Gen_Images_Job::summary( Kashiwazaki_Next_Gen_Images_Job::get() );
		$state   = $job ? $job['state'] : 'none';

		if ( empty( $formats ) ) {
			$url = admin_url( 'admin.php?page=' . KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG );
			echo '<div class="notice notice-error inline"><p>' . esc_html__( '変換できる形式がありません。「設定」で使いたい形式をオンにし、「診断」で作れる形式を確認してください。', 'wp-plugin-kashiwazaki-next-gen-images' ) . ' ';
			echo '<a href="' . esc_url( $url ) . '">' . esc_html__( '設定', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a> · <a href="' . esc_url( add_query_arg( 'tab', 'status', $url ) ) . '">' . esc_html__( '診断', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a> · <a href="' . esc_url( $url . '#kashiwazaki-next-gen-images-ctkimg' ) . '">' . esc_html__( 'ctkimg の入手と設定', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a></p></div>';
		}

		// 既存の画像を一括変換。
		echo '<section class="kashiwazaki-next-gen-images-card kashiwazaki-next-gen-images-card-wide" style="margin-top:0">';
		echo '<header class="kashiwazaki-next-gen-images-card-head"><span class="dashicons dashicons-images-alt2" aria-hidden="true"></span><div><h2 class="kashiwazaki-next-gen-images-card-title">' . esc_html__( '既存の画像を一括変換', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</h2><p class="kashiwazaki-next-gen-images-card-sub">' . esc_html__( 'メディアライブラリの画像を、1 枚ずつ順番に変換します', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p></div></header>';
		echo '<div class="kashiwazaki-next-gen-images-card-body">';

		// 「処理が必要」は、一括変換の対象と同じ規則（needs_work）で数えた数。未変換の画像に加えて、設定の切り替えで AVIF の作成・片付けが要る画像、
		// 変換ファイルが消えた画像、元画像が差し替わった画像も入る。画像が多くて数えきれなかったときは null。
		$needs = ( array_key_exists( 'needs', $stats ) && null !== $stats['needs'] ) ? (int) $stats['needs'] : null;
		echo '<div class="kashiwazaki-next-gen-images-stats">';
		foreach ( array(
			array( number_format_i18n( (int) $stats['images'] ), __( '画像の総数', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
			array( number_format_i18n( (int) $stats['attachments'] ), __( '変換済み', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
			array( null === $needs ? '—' : number_format_i18n( $needs ), __( '処理が必要', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
		) as $stat ) {
			echo '<div class="kashiwazaki-next-gen-images-stat"><strong>' . esc_html( $stat[0] ) . '</strong><span>' . esc_html( $stat[1] ) . '</span></div>';
		}
		echo '</div>';
		if ( null === $needs ) {
			echo '<p class="description">' . esc_html__( '処理が必要な画像の数を、時間内に調べきれませんでした（画像が多い・サーバーが混んでいる など）。「一括変換を開始」を押すと、必要な画像だけを処理します。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		} elseif ( $needs > 0 && 'running' !== $state ) {
			echo '<p class="description">' . esc_html__( '処理が必要な画像があります。「一括変換を開始」を押すと、必要な画像だけを処理します（設定を切り替えたあとの作成・片付けも含みます）。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		}

		// 開始前のオプション（実行中は変えられない）。
		echo '<div class="kashiwazaki-next-gen-images-row"><div class="kashiwazaki-next-gen-images-row-label"><label for="kashiwazaki-next-gen-images-retry">' . esc_html__( '以前に失敗した画像も試す', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</label>' . self::ui_tip( 'kashiwazaki-next-gen-images-tip-retry', __( '前回うまく変換できなかった画像を、もう一度試します。', 'wp-plugin-kashiwazaki-next-gen-images' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="kashiwazaki-next-gen-images-row-control"><label class="kashiwazaki-next-gen-images-switch"><input type="checkbox" id="kashiwazaki-next-gen-images-retry"><span class="kashiwazaki-next-gen-images-switch-track" aria-hidden="true"></span></label></div></div>';
		echo '<div class="kashiwazaki-next-gen-images-row"><div class="kashiwazaki-next-gen-images-row-label"><label for="kashiwazaki-next-gen-images-force">' . esc_html__( 'すべて作り直す', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</label>' . self::ui_tip( 'kashiwazaki-next-gen-images-tip-force', __( '変換済みの画像も含めて、すべて作り直します。画質を変えたあとに使います（「PNG・GIF は劣化なしで変換」の切り替えや、未変換の画像の変換には不要です）。', 'wp-plugin-kashiwazaki-next-gen-images' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="kashiwazaki-next-gen-images-row-control"><label class="kashiwazaki-next-gen-images-switch"><input type="checkbox" id="kashiwazaki-next-gen-images-force"><span class="kashiwazaki-next-gen-images-switch-track" aria-hidden="true"></span></label></div></div>';

		$running = ( 'running' === $state );
		$paused  = ( 'paused' === $state && $job && 'convert' === $job['kind'] );
		echo '<p class="kashiwazaki-next-gen-images-actions">';
		echo '<button type="button" class="button button-primary button-large" id="kashiwazaki-next-gen-images-start"' . ( ( empty( $formats ) || $running ) ? ' disabled' : '' ) . '>' . esc_html( $paused ? __( '続きから再開', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( '一括変換を開始', 'wp-plugin-kashiwazaki-next-gen-images' ) ) . '</button> ';
		echo '<button type="button" class="button button-large" id="kashiwazaki-next-gen-images-stop"' . ( $running ? '' : ' disabled' ) . '>' . esc_html__( '停止', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</button> ';
		echo '<button type="button" class="button button-large" id="kashiwazaki-next-gen-images-restart"' . ( $paused ? '' : ' hidden' ) . '>' . esc_html__( '最初からやり直す', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</button>';
		echo '</p>';

		// 進捗（サーバーに保存された状態をそのまま表示する）。
		echo '<div id="kashiwazaki-next-gen-images-job"' . ( $job ? '' : ' hidden' ) . '>';
		echo '<div class="kashiwazaki-next-gen-images-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( $job ? (string) $job['percent'] : '0' ) . '"><div class="kashiwazaki-next-gen-images-progress-bar' . ( 'done' === $state ? ' is-done' : ( 'running' === $state ? ' is-running' : '' ) ) . '" style="width:' . esc_attr( $job ? (string) $job['percent'] : '0' ) . '%"></div></div>';
		echo '<p class="kashiwazaki-next-gen-images-status' . ( $running ? ' is-running' : '' ) . '" aria-live="off">' . esc_html( $job ? $job['percent'] . '% — ' . $job['text'] : '' ) . '</p>';
		echo '<p class="kashiwazaki-next-gen-images-meta" aria-hidden="true"></p>';
		echo '<ul class="kashiwazaki-next-gen-images-log">';
		if ( $job ) {
			foreach ( $job['log'] as $row ) {
				echo '<li' . ( $row['e'] ? ' class="is-error"' : '' ) . '>' . esc_html( $row['m'] ) . '</li>';
			}
		}
		echo '</ul></div>';
		echo '<p class="kashiwazaki-next-gen-images-hint">' . esc_html__( '別のページに移っても、管理画面を開いている間は処理が進みます。止めても、続きから再開できます。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		echo '</div></section>';

		// 変換済みファイルの削除。
		echo '<section class="kashiwazaki-next-gen-images-card kashiwazaki-next-gen-images-card-wide">';
		echo '<header class="kashiwazaki-next-gen-images-card-head"><span class="dashicons dashicons-trash" aria-hidden="true"></span><div><h2 class="kashiwazaki-next-gen-images-card-title">' . esc_html__( '変換済みファイルの削除', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</h2><p class="kashiwazaki-next-gen-images-card-sub">' . esc_html__( 'このプラグインが作った WebP / AVIF だけを消します。元の画像は消えません', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p></div></header>';
		echo '<div class="kashiwazaki-next-gen-images-card-body"><div class="kashiwazaki-next-gen-images-row"><div class="kashiwazaki-next-gen-images-row-label"><span class="kashiwazaki-next-gen-images-label-text">' . esc_html__( 'すべての変換済みファイルを削除', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>' . self::ui_tip( 'kashiwazaki-next-gen-images-tip-remove', __( '削除後は、サイトは元の画像で表示されます。ページキャッシュ系のプラグインやサーバーのキャッシュを使っている場合は、削除したあとでキャッシュも消してください。古い表示が残ると、対応ブラウザで画像が表示されなくなります。', 'wp-plugin-kashiwazaki-next-gen-images' ) ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="kashiwazaki-next-gen-images-row-control"><button type="button" class="button button-secondary" id="kashiwazaki-next-gen-images-remove"' . ( $running ? ' disabled' : '' ) . '>' . esc_html__( '削除する', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</button></div></div></div>';
		echo '</section>';
	}

	/**
	 * 診断タブ。
	 *
	 * @return void
	 */
	private static function render_status_tab() {
		$info    = Kashiwazaki_Next_Gen_Images_Engine::library_info();
		$support = Kashiwazaki_Next_Gen_Images_Engine::support();
		$tests   = Kashiwazaki_Next_Gen_Images_Engine::test_results();
		$stats   = Kashiwazaki_Next_Gen_Images_Converter::stats( isset( $_GET['recount'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$mime    = get_option( Kashiwazaki_Next_Gen_Images_Settings::MIME_OPTION, array() );
		$yes     = '<span class="kashiwazaki-next-gen-images-ok">' . esc_html__( '○ 利用可', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';
		$no      = '<span class="kashiwazaki-next-gen-images-ng">' . esc_html__( '× 利用不可', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';

		// 変換エンジン。
		echo '<div class="kashiwazaki-next-gen-images-box"><h2>' . esc_html__( '変換エンジン（このサーバーの対応状況）', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</h2>';
		echo '<table class="widefat striped kashiwazaki-next-gen-images-engines"><thead><tr><th>' . esc_html__( 'ライブラリ', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</th><th>WebP</th><th>AVIF</th><th>' . esc_html__( '備考', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</th></tr></thead><tbody>';
		echo '<tr><td>GD</td><td>' . ( ! empty( $tests['gd']['webp'] ) ? $yes : $no ) . '</td><td>' . ( ! empty( $tests['gd']['avif'] ) ? $yes : $no ) . '</td><td>' . esc_html( $info['gd_loaded'] ? $info['gd_version'] : __( '未導入', 'wp-plugin-kashiwazaki-next-gen-images' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<tr><td>Imagick</td><td>' . ( ! empty( $tests['imagick']['webp'] ) ? $yes : $no ) . '</td><td>' . ( ! empty( $tests['imagick']['avif'] ) ? $yes : $no ) . '</td><td>' . esc_html( $info['imagick_loaded'] ? $info['imagick_version'] : __( '未導入', 'wp-plugin-kashiwazaki-next-gen-images' ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$unavailable = $info['ctkimg_configured'] ? $no : '—';
		echo '<tr><td>' . esc_html__( 'ctkimg（外部プログラム）', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</td><td>' . ( ! empty( $tests['ctkimg']['webp'] ) ? $yes : $unavailable ) . '</td><td>' . ( ! empty( $tests['ctkimg']['avif'] ) ? $yes : $unavailable ) . '</td><td>' . esc_html( self::ctkimg_note( $info, $tests ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( '「○ 利用可」は小さな画像を実際に作れたという意味です。「—」は未設定です。ファイルや権限を直したら「動作確認をやり直す」を押してください。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		foreach ( array( 'webp' => 'WebP', 'avif' => 'AVIF' ) as $format => $name ) {
			$order = self::engine_summary( Kashiwazaki_Next_Gen_Images_Engine::engines_for( $format ) );
			if ( ! Kashiwazaki_Next_Gen_Images_Settings::get( 'enable_' . $format ) ) {
				$order = __( '「変換する形式」でオフになっています。', 'wp-plugin-kashiwazaki-next-gen-images' );
			} elseif ( '' === $order ) {
				$order = __( '現在は作れません。', 'wp-plugin-kashiwazaki-next-gen-images' );
			}
			echo '<p><strong>' . esc_html( $name ) . '</strong>　' . esc_html( $order ) . '</p>';
		}
		if ( Kashiwazaki_Next_Gen_Images_Settings::get( 'png_lossless' ) ) {
			echo '<p class="description">' . esc_html__( '「PNG・GIF は劣化なしで変換」がオンのため、PNG・GIF では AVIF を作らず、劣化なしの WebP に対応する Imagick または GD を使います。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		}
		self::render_ctkimg_entry( $support, $info['ctkimg_configured'], true );
		echo '<p><button type="button" class="button" id="kashiwazaki-next-gen-images-engine-test">' . esc_html__( '動作確認をやり直す', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</button> <span id="kashiwazaki-next-gen-images-engine-test-result"></span></p>';
		echo '</div>';

		// サーバー環境。
		$max_exec = (int) ini_get( 'max_execution_time' );
		echo '<div class="kashiwazaki-next-gen-images-box"><h2>' . esc_html__( 'サーバー環境', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</h2><table class="widefat striped"><tbody>';
		$rows = array(
			array( 'PHP', PHP_VERSION ),
			array( 'memory_limit', (string) ini_get( 'memory_limit' ) ),
			array( 'max_execution_time', $max_exec > 0 ? $max_exec . ' ' . __( '秒', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( '無制限', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
			array( __( '1 回の処理に使う時間（自動）', 'wp-plugin-kashiwazaki-next-gen-images' ), round( Kashiwazaki_Next_Gen_Images_Engine::time_budget() ) . ' ' . __( '秒', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
			array( 'WP-Cron', ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? __( '無効（DISABLE_WP_CRON）。「あとで自動」は、サーバーの cron から wp-cron.php を呼ぶ設定が無いと動きません。「アップロード時（おすすめ）」をおすすめします。', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( '有効', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
			array( __( 'アップロードフォルダ', 'wp-plugin-kashiwazaki-next-gen-images' ), wp_is_writable( Kashiwazaki_Next_Gen_Images_Converter::uploads_basedir() ) ? __( '書き込み可', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( '書き込み不可（変換ファイルを保存できません）', 'wp-plugin-kashiwazaki-next-gen-images' ) ),
		);
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row" style="width:240px">' . esc_html( $row[0] ) . '</th><td>' . esc_html( $row[1] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		// 配信テスト。
		echo '<div class="kashiwazaki-next-gen-images-box"><h2>' . esc_html__( '配信テスト（サーバーが WebP・AVIF を正しく配信できるか）', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</h2>';
		echo '<p>' . esc_html__( 'サーバーが .webp / .avif を正しい種類（Content-Type）で配信しない場合、ブラウザが画像を表示できません。そのため、テストで問題が見つかった形式は自動的に配信を止めます。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		echo '<table class="widefat striped"><tbody>';
		foreach ( array( 'webp', 'avif' ) as $f ) {
			$state = ( is_array( $mime ) && isset( $mime[ $f ] ) ) ? $mime[ $f ] : 'unknown';
			$note  = ( is_array( $mime ) && isset( $mime[ $f . '_note' ] ) ) ? $mime[ $f . '_note' ] : '';
			echo '<tr><th scope="row" style="width:240px">' . esc_html( strtoupper( $f ) ) . '</th><td id="kashiwazaki-next-gen-images-mime-' . esc_attr( $f ) . '">' . esc_html( self::mime_state_label( $state ) . ( '' !== $note ? ' — ' . $note : '' ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p><button type="button" class="button" id="kashiwazaki-next-gen-images-mime-test">' . esc_html__( '配信テストを実行', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</button> <span id="kashiwazaki-next-gen-images-mime-test-result"></span></p>';

		// 種類の指定を、このプラグインが画像フォルダの .htaccess に書き足して直す（手で .htaccess を書かなくて済むように）。
		// 対象は、このサイトで実際に使う形式（作れる、またはすでに変換ファイルがある）だけ。
		$fix_formats = array();
		foreach ( Kashiwazaki_Next_Gen_Images_Settings::enabled_formats() as $f ) {
			$state  = ( is_array( $mime ) && isset( $mime[ $f ] ) ) ? $mime[ $f ] : 'unknown';
			$in_use = ! empty( $support[ $f ] ) || ! empty( $stats['files'][ $f ] );
			if ( $in_use && in_array( $state, array( 'warn', 'ng' ), true ) ) {
				$fix_formats[] = strtoupper( $f );
			}
		}
		if ( self::mime_fix_present() ) {
			echo '<p>' . esc_html__( 'このプラグインが、画像フォルダの設定ファイル（.htaccess）に、WebP・AVIF の種類の指定を書き足しています。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
			echo '<p><button type="button" class="button" id="kashiwazaki-next-gen-images-mime-unfix">' . esc_html__( '書き足した指定を消す', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</button> <span id="kashiwazaki-next-gen-images-mime-unfix-result"></span></p>';
		} elseif ( ! empty( $fix_formats ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: format names */
					__( 'サーバーが %s を正しい種類で返していません。下のボタンを押すと、画像フォルダの設定ファイル（.htaccess）に種類の指定を書き足して直します。先にテスト用のフォルダで試し、うまくいかないときは何も変更しません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
					implode( '・', $fix_formats )
				)
			) . '</p>';
			echo '<p><button type="button" class="button button-primary" id="kashiwazaki-next-gen-images-mime-fix">' . esc_html__( '自動で直す', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</button> <span id="kashiwazaki-next-gen-images-mime-fix-result"></span></p>';
		}

		echo '<details><summary>' . esc_html__( '自動で直せないとき・手で直すときの方法（Apache 系のレンタルサーバー向け）', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</summary>';
		echo '<p>' . esc_html__( 'サイトのトップフォルダ（WordPress のフォルダ）の .htaccess に、次の 4 行を追記してから、もう一度テストしてください。', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</p>';
		echo '<pre class="kashiwazaki-next-gen-images-code">&lt;IfModule mod_mime.c&gt;
AddType image/webp .webp
AddType image/avif .avif
&lt;/IfModule&gt;</pre></details>';
		echo '</div>';

		// 実績。
		echo '<div class="kashiwazaki-next-gen-images-box"><h2>' . esc_html__( '変換の実績', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</h2>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( '形式', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</th><th>' . esc_html__( 'ファイル数', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</th><th>' . esc_html__( '元の合計', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</th><th>' . esc_html__( '変換後の合計', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</th><th>' . esc_html__( '削減', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</th></tr></thead><tbody>';
		foreach ( array( 'webp', 'avif' ) as $f ) {
			$src   = (int) $stats['src_bytes'][ $f ];
			$out   = (int) $stats['out_bytes'][ $f ];
			$ratio = $src > 0 ? round( ( 1 - $out / $src ) * 100 ) : 0;
			echo '<tr><td>' . esc_html( strtoupper( $f ) ) . '</td><td>' . esc_html( (string) $stats['files'][ $f ] ) . '</td><td>' . esc_html( size_format( $src ) ?: '0 B' ) . '</td><td>' . esc_html( size_format( $out ) ?: '0 B' ) . '</td><td>' . esc_html( size_format( max( 0, $src - $out ) ) ?: '0 B' ) . ' (' . esc_html( (string) $ratio ) . '%)</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: image count, 2: converted attachments, 3: failed attachments */
				__( '画像 %1$d 枚中、変換済み %2$d 枚、失敗 %3$d 枚。集計は 10 分ごとに更新されます。', 'wp-plugin-kashiwazaki-next-gen-images' ),
				$stats['images'],
				$stats['attachments'],
				$stats['failed']
			)
		) . ' <a href="' . esc_url( add_query_arg( array( 'page' => KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG, 'tab' => 'status', 'recount' => 1 ), admin_url( 'admin.php' ) ) ) . '">' . esc_html__( '今すぐ再集計', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * 配信テストの状態名。
	 *
	 * @param string $state ok|warn|ng|unknown。
	 * @return string
	 */
	private static function mime_state_label( $state ) {
		switch ( $state ) {
			case 'ok':
				return __( '正常（配信できます）', 'wp-plugin-kashiwazaki-next-gen-images' );
			case 'warn':
				return __( '注意（種類の指定が不正ですが、ブラウザが補って表示できる見込みです）', 'wp-plugin-kashiwazaki-next-gen-images' );
			case 'ng':
				return __( '問題あり（この形式の配信を止めています）', 'wp-plugin-kashiwazaki-next-gen-images' );
			default:
				return __( '未確認', 'wp-plugin-kashiwazaki-next-gen-images' );
		}
	}

	/* ------------------------------------------------------------------ */
	/* 配信テスト                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * 状態が未確認のときだけ、設定画面を開いたついでに 1 回テストする。
	 *
	 * @return void
	 */
	private static function maybe_auto_mime_test() {
		$mime = get_option( Kashiwazaki_Next_Gen_Images_Settings::MIME_OPTION, null );
		if ( is_array( $mime ) && ! empty( $mime['time'] ) ) {
			return;
		}
		if ( ! Kashiwazaki_Next_Gen_Images_Settings::get( 'delivery_enabled' ) ) {
			return;
		}
		self::run_mime_test();
	}

	/**
	 * .webp / .avif の小さなテストファイルを置いて、サーバーが返す Content-Type を確かめる。
	 *
	 * @return array 形式ごとの状態。
	 */
	public static function run_mime_test() {
		$uploads = wp_get_upload_dir();
		$result  = array(
			'webp' => 'unknown',
			'avif' => 'unknown',
			'time' => time(),
		);
		if ( empty( $uploads['basedir'] ) || ! empty( $uploads['error'] ) ) {
			update_option( Kashiwazaki_Next_Gen_Images_Settings::MIME_OPTION, $result, true );
			return $result;
		}

		$probe = self::mime_probe( false );
		if ( empty( $probe ) ) {
			$result['webp_note'] = $result['avif_note'] = __( 'テスト用のフォルダを作れませんでした', 'wp-plugin-kashiwazaki-next-gen-images' );
			update_option( Kashiwazaki_Next_Gen_Images_Settings::MIME_OPTION, $result, true );
			return $result;
		}

		foreach ( $probe as $ext => $row ) {
			if ( '' !== $row['error'] ) {
				$result[ $ext ]           = 'unknown';
				$result[ $ext . '_note' ] = $row['error'];
				continue;
			}
			if ( 200 !== $row['code'] ) {
				$result[ $ext ]           = 'unknown';
				$result[ $ext . '_note' ] = 'HTTP ' . $row['code'];
				continue;
			}
			if ( $row['ok'] ) {
				$result[ $ext ] = 'ok';
			} else {
				$result[ $ext ]           = $row['nosniff'] ? 'ng' : 'warn';
				$result[ $ext . '_note' ] = 'Content-Type: ' . ( '' !== $row['type'] ? $row['type'] : '(none)' );
			}
		}

		update_option( Kashiwazaki_Next_Gen_Images_Settings::MIME_OPTION, $result, true );
		return $result;
	}

	/**
	 * テスト用の小さなファイルを画像フォルダの中に置き、サーバーが返す状態と種類（Content-Type）を確かめる。
	 *
	 * テスト用のファイルは、実際の変換ファイルと同じ「元の拡張子＋形式」の名前（t.jpg.webp / t.jpg.avif）にする。
	 * サーバーは、知らない拡張子があると手前の拡張子（.jpg）で種類を決めるので、「t.avif」では実際の配信と結果が違ってしまう。
	 *
	 * @param bool $own_htaccess true なら、テスト用フォルダの中に種類の指定（.htaccess）を置いて試す（画像フォルダ本体には触らない）。
	 * @return array 形式ごとに error(string)・code(int)・type(string)・ok(bool)・nosniff(bool)。テスト用フォルダを作れなければ空の配列。
	 */
	private static function mime_probe( $own_htaccess ) {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) || ! empty( $uploads['error'] ) ) {
			return array();
		}
		$sub = 'kashiwazaki-next-gen-images-test-' . wp_generate_password( 8, false );
		$dir = trailingslashit( $uploads['basedir'] ) . $sub;
		$url = trailingslashit( $uploads['baseurl'] ) . $sub;
		if ( ! wp_mkdir_p( $dir ) ) {
			return array();
		}

		$bodies = array(
			'webp' => 'RIFF' . pack( 'V', 4 + 8 + 10 ) . 'WEBPVP8 ' . pack( 'V', 10 ) . str_repeat( "\0", 10 ),
			'avif' => pack( 'N', 24 ) . 'ftypavif' . pack( 'N', 0 ) . 'avifmif1',
		);
		$wanted = array(
			'webp' => 'image/webp',
			'avif' => 'image/avif',
		);
		foreach ( $bodies as $ext => $body ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/t.jpg.' . $ext, $body );
		}
		if ( $own_htaccess ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/.htaccess', implode( "\n", self::mime_fix_lines() ) . "\n" );
		}

		$out = array();
		foreach ( $wanted as $ext => $type ) {
			$row      = array(
				'error'   => '',
				'code'    => 0,
				'type'    => '',
				'ok'      => false,
				'nosniff' => false,
			);
			$response = wp_remote_head(
				$url . '/t.jpg.' . $ext . '?_=' . time(),
				array(
					'timeout'     => 8,
					'redirection' => 3,
					'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
				)
			);
			if ( is_wp_error( $response ) ) {
				$row['error'] = $response->get_error_message();
			} else {
				$row['code']    = (int) wp_remote_retrieve_response_code( $response );
				$row['type']    = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
				$row['ok']      = ( 200 === $row['code'] && 0 === strpos( $row['type'], $type ) );
				$row['nosniff'] = ( false !== stripos( (string) wp_remote_retrieve_header( $response, 'x-content-type-options' ), 'nosniff' ) );
			}
			$out[ $ext ] = $row;
		}

		foreach ( array_keys( $bodies ) as $ext ) {
			wp_delete_file( $dir . '/t.jpg.' . $ext );
		}
		if ( $own_htaccess ) {
			wp_delete_file( $dir . '/.htaccess' );
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rmdir_rmdir

		return $out;
	}

	/**
	 * 画像フォルダの .htaccess に書き足す内容（WebP・AVIF の種類の指定）。
	 *
	 * @return string[]
	 */
	private static function mime_fix_lines() {
		return array(
			'<IfModule mod_mime.c>',
			'AddType image/webp .webp',
			'AddType image/avif .avif',
			'</IfModule>',
		);
	}

	/**
	 * 画像フォルダの .htaccess の場所。画像フォルダが使えないときは空文字。
	 *
	 * @return string
	 */
	private static function mime_fix_file() {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['basedir'] ) || ! empty( $uploads['error'] ) ) {
			return '';
		}
		return trailingslashit( $uploads['basedir'] ) . '.htaccess';
	}

	/**
	 * このプラグインが、画像フォルダの .htaccess に種類の指定を書き足しているか。
	 *
	 * @return bool
	 */
	public static function mime_fix_present() {
		$file = self::mime_fix_file();
		if ( '' === $file || ! is_file( $file ) ) {
			return false;
		}
		$content = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return is_string( $content ) && false !== strpos( $content, '# BEGIN ' . self::HTACCESS_MARKER );
	}

	/**
	 * サーバーが WebP・AVIF を正しい種類で返すよう、画像フォルダの .htaccess に種類の指定を書き足す。
	 *
	 * 手順: (1) テスト用フォルダの中だけで試す → (2) 効くと分かったら画像フォルダの .htaccess に書き足す
	 * → (3) 書いたあとにもう一度確かめる。(1) で効かない・エラーになるサーバーでは、何も変更しない。
	 * (3) で想定と違えば、書く前の状態に戻す。
	 *
	 * @return array ok(bool)・message(string)。
	 */
	public static function apply_mime_fix() {
		$file = self::mime_fix_file();
		if ( '' === $file ) {
			return array(
				'ok'      => false,
				'message' => __( '画像フォルダを使えないため、直せませんでした。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			);
		}
		if ( ! function_exists( 'insert_with_markers' ) ) {
			require_once ABSPATH . 'wp-admin/includes/misc.php';
		}

		// (0) すでに正しい種類で返っているなら、何も書かない。
		$now = self::mime_probe( false );
		if ( empty( $now ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'テスト用のフォルダを作れないため、直せませんでした。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			);
		}
		$already = true;
		foreach ( $now as $row ) {
			if ( ! $row['ok'] ) {
				$already = false;
			}
		}
		if ( $already ) {
			self::run_mime_test();
			return array(
				'ok'      => true,
				'message' => __( 'すでに正しい種類で返っています。変更は不要でした。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			);
		}

		// (1) テスト用フォルダの中だけで試す。
		$probe = self::mime_probe( true );
		if ( empty( $probe ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'テスト用のフォルダを作れないため、直せませんでした。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			);
		}
		foreach ( $probe as $row ) {
			if ( '' !== $row['error'] || 200 !== $row['code'] ) {
				return array(
					'ok'      => false,
					'message' => __( 'このサーバーでは、この方法を使えませんでした（テスト用のフォルダで試したところ、エラーになりました）。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
				);
			}
			if ( ! $row['ok'] ) {
				return array(
					'ok'      => false,
					'message' => __( 'このサーバーでは、.htaccess による指定が効きませんでした（.htaccess を使わない種類のサーバーの可能性があります）。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
				);
			}
		}

		// (2) 画像フォルダの .htaccess に書き足す（すでにある内容は残す）。元に戻せるよう、書く前の状態を控える。
		$existed = file_exists( $file );
		$before  = $existed ? file_get_contents( $file ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( $existed && ! is_string( $before ) ) {
			return array(
				'ok'      => false,
				'message' => __( '画像フォルダの設定ファイル（.htaccess）を読めないため、直せませんでした。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			);
		}
		if ( ! insert_with_markers( $file, self::HTACCESS_MARKER, self::mime_fix_lines() ) ) {
			if ( ! self::mime_fix_restore( $file, $existed, $before ) ) {
				return array(
					'ok'      => false,
					'message' => __( '画像フォルダに設定ファイル（.htaccess）を書けず、書きかけの状態を元に戻すこともできませんでした。', 'wp-plugin-kashiwazaki-next-gen-images' ) . ' ' . self::mime_fix_manual_message( $file ),
				);
			}
			return array(
				'ok'      => false,
				'message' => __( '画像フォルダに設定ファイル（.htaccess）を書けませんでした。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			);
		}

		// (3) 書いたあとに確かめる（今度はテスト用フォルダに指定を置かない。画像フォルダに書いた指定が効いているかを見る）。
		$check = self::mime_probe( false );
		$good  = ! empty( $check );
		foreach ( $check as $row ) {
			if ( ! $row['ok'] ) {
				$good = false;
			}
		}
		if ( ! $good ) {
			if ( ! self::mime_fix_restore( $file, $existed, $before ) ) {
				return array(
					'ok'      => false,
					'message' => __( '書き足したあとの確認で、想定どおりになりませんでした。書き足した指定を元に戻すこともできませんでした。', 'wp-plugin-kashiwazaki-next-gen-images' ) . ' ' . self::mime_fix_manual_message( $file ),
				);
			}
			return array(
				'ok'      => false,
				'message' => __( '書き足したあとの確認で、想定どおりになりませんでした。書き足す前の状態に戻しました。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			);
		}

		self::run_mime_test();
		return array(
			'ok'      => true,
			'message' => __( '直しました。サーバーが WebP・AVIF を正しい種類で返すようになりました。', 'wp-plugin-kashiwazaki-next-gen-images' ),
		);
	}

	/**
	 * 画像フォルダの .htaccess を、書き足す前の状態に戻す。
	 *
	 * @param string      $file    .htaccess の場所。
	 * @param bool        $existed 書き足す前に、ファイルがあったか。
	 * @param string|null $before  書き足す前の中身。
	 * @return bool 戻せたら true。
	 */
	private static function mime_fix_restore( $file, $existed, $before ) {
		if ( $existed ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$written = file_put_contents( $file, (string) $before, LOCK_EX );
			clearstatcache( true, $file );
			$now = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			// 書けたバイト数と、読み直した中身が書く前と同じかで、戻せたかを確かめる。
			return strlen( (string) $before ) === $written && is_string( $now ) && $now === (string) $before;
		}
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
			clearstatcache( true, $file );
		}
		return ! file_exists( $file );
	}

	/**
	 * 戻しに失敗したときの文言（どこを直せばよいかを書く）。
	 *
	 * @param string $file .htaccess の場所。
	 * @return string
	 */
	private static function mime_fix_manual_message( $file ) {
		return sprintf(
			/* translators: %s: path of the .htaccess file */
			__( '%s の「# BEGIN Kashiwazaki Next-Gen Images」から「# END Kashiwazaki Next-Gen Images」までの行を、手で消してください。', 'wp-plugin-kashiwazaki-next-gen-images' ),
			$file
		);
	}

	/**
	 * 画像フォルダの .htaccess から、このプラグインが書き足した種類の指定だけを取り除く。
	 * 他の内容は残す。取り除いたあと何も残らなければ、ファイルごと消す。
	 *
	 * @return array ok(bool)・message(string)。
	 */
	public static function remove_mime_fix() {
		$file = self::mime_fix_file();
		if ( '' !== $file && is_file( $file ) ) {
			$content = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( ! is_string( $content ) ) {
				// 読めない（権限など）。指定が残っているかどうかも分からないので、消したとは言わない。
				return array(
					'ok'      => false,
					'message' => __( '画像フォルダの設定ファイル（.htaccess）を読めないため、書き足した指定を消せませんでした。', 'wp-plugin-kashiwazaki-next-gen-images' ) . ' ' . self::mime_fix_manual_message( $file ),
				);
			}
			if ( false !== strpos( $content, '# BEGIN ' . self::HTACCESS_MARKER ) ) {
				$marker = preg_quote( self::HTACCESS_MARKER, '/' );
				// 目印の行から目印の行までと、その直前の改行 1 つ（書き足したときに入った区切り）を取り除く。前後の内容は 1 文字も変えない
				// （目印の行の後ろの改行は、消さずに残す。改行が CRLF のファイルでも「\r」だけを消してしまわないよう、先読みで確かめるだけにする）。
				$rest = preg_replace( '/(?:\r?\n)?^[ \t]*# BEGIN ' . $marker . '[ \t]*\r?\n.*?^[ \t]*# END ' . $marker . '[ \t]*(?=\r?\n|\z)/ms', '', $content );
				if ( ! is_string( $rest ) || false !== strpos( $rest, '# BEGIN ' . self::HTACCESS_MARKER ) ) {
					return array(
						'ok'      => false,
						'message' => __( '書き足した指定を取り除けませんでした。何も変更していません。', 'wp-plugin-kashiwazaki-next-gen-images' ),
					);
				}
				if ( '' === trim( $rest ) ) {
					wp_delete_file( $file );
					clearstatcache( true, $file );
					$done = ! file_exists( $file );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
					$written = file_put_contents( $file, $rest, LOCK_EX );
					clearstatcache( true, $file );
					$now  = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$done = ( strlen( $rest ) === $written && is_string( $now ) && false === strpos( $now, '# BEGIN ' . self::HTACCESS_MARKER ) );
				}
				if ( ! $done ) {
					// 書けなかった・消せなかった（権限など）。指定が残っているので、消したとは言わない。
					self::run_mime_test();
					return array(
						'ok'      => false,
						'message' => __( '書き足した指定を消せませんでした（画像フォルダの設定ファイル（.htaccess）を書き換えられません）。', 'wp-plugin-kashiwazaki-next-gen-images' ) . ' ' . self::mime_fix_manual_message( $file ),
					);
				}
			}
		}
		self::run_mime_test();
		return array(
			'ok'      => true,
			'message' => __( '書き足した指定を消しました。', 'wp-plugin-kashiwazaki-next-gen-images' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	/**
	 * AJAX の共通確認（nonce と権限）。失敗したら即終了する。
	 *
	 * @param string   $capability 必要な権限。
	 * @param int|null $post_id    対象の添付ファイル（あればその編集権限を確認）。
	 * @return void
	 */
	private static function ajax_guard( $capability, $post_id = null ) {
		// 途中で notice 等が出力されても JSON が壊れないよう、出力をいったん溜める。
		ob_start();
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			self::respond( array( 'message' => 'nonce' ), false, 403 );
		}
		$allowed = $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( $capability );
		if ( ! $allowed ) {
			self::respond( array( 'message' => 'forbidden' ), false, 403 );
		}
	}

	/**
	 * JSON を返して終了する。溜まった余計な出力は捨てる。
	 *
	 * @param array $data    返すデータ。
	 * @param bool  $success 成功か。
	 * @param int   $status  HTTP ステータス。
	 * @return void
	 */
	private static function respond( array $data, $success = true, $status = 200 ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( $success ) {
			wp_send_json_success( $data, $status );
		}
		wp_send_json_error( $data, $status );
	}

	/**
	 * 1 枚変換する。
	 *
	 * @return void
	 */
	public static function ajax_convert() {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::ajax_guard( 'upload_files', $id ?: -1 );
		if ( ! $id || ! Kashiwazaki_Next_Gen_Images_Converter::is_supported_attachment( $id ) ) {
			self::respond( array( 'message' => 'unsupported' ), false, 400 );
		}

		// 共用サーバーの実行時間制限を延ばせるなら延ばす（禁止されていても処理は時間を区切るので問題ない）。
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		}

		$force        = ! empty( $_POST['force'] ) && current_user_can( 'manage_options' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$retry        = ! empty( $_POST['retry_failed'] ) || $force; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$force_token  = isset( $_POST['force_token'] ) ? substr( preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['force_token'] ) ) ), 0, 16 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$res = Kashiwazaki_Next_Gen_Images_Converter::convert_attachment(
			$id,
			array(
				'force'        => $force,
				'retry_failed' => $retry,
				'force_token'  => $force_token,
				'deadline'     => Kashiwazaki_Next_Gen_Images_Engine::deadline(),
			)
		);

		self::respond(
			array(
				'id'           => $id,
				'title'        => wp_strip_all_tags( get_the_title( $id ) ),
				'state'        => $res['state'],
				'converted'    => (int) $res['converted'],
				'saved'        => (int) $res['saved'],
				'errors'       => array_slice( array_map( 'strval', (array) $res['errors'] ), 0, 5 ),
				'force_token'  => isset( $res['force_token'] ) ? (string) $res['force_token'] : '',
				'message'      => (string) $res['message'],
				'status_html'  => self::status_html( $id ),
			)
		);
	}

	/**
	 * 一括処理（変換・削除）を始める。停止中の同じ処理があれば、続きから再開する。
	 *
	 * @return void
	 */
	public static function ajax_job_start() {
		self::ajax_guard( 'manage_options' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$kind = ( isset( $_POST['kind'] ) && 'remove' === sanitize_key( wp_unslash( $_POST['kind'] ) ) ) ? 'remove' : 'convert';
		$job  = Kashiwazaki_Next_Gen_Images_Job::start(
			$kind,
			array(
				'force'   => ! empty( $_POST['force'] ),
				'retry'   => ! empty( $_POST['retry_failed'] ),
				'restart' => ! empty( $_POST['restart'] ),
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		self::respond(
			array(
				'job'  => Kashiwazaki_Next_Gen_Images_Job::summary( $job ),
				'busy' => false,
			)
		);
	}

	/**
	 * 一括処理を少し進める。画面から繰り返し呼ばれる。
	 *
	 * @return void
	 */
	public static function ajax_job_tick() {
		self::ajax_guard( 'manage_options' );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		self::respond( Kashiwazaki_Next_Gen_Images_Job::tick( 10.0 ) );
	}

	/**
	 * 一括処理の今の状態を返す（何も進めない。画面が数字を更新するために、短い間隔で呼ぶ）。
	 *
	 * @return void
	 */
	public static function ajax_job_status() {
		self::ajax_guard( 'manage_options' );
		self::respond(
			array(
				'job'  => Kashiwazaki_Next_Gen_Images_Job::summary( Kashiwazaki_Next_Gen_Images_Job::get() ),
				'busy' => false,
			)
		);
	}

	/**
	 * 一括処理を止める（続きから再開できる）。
	 *
	 * @return void
	 */
	public static function ajax_job_stop() {
		self::ajax_guard( 'manage_options' );
		$job = Kashiwazaki_Next_Gen_Images_Job::stop();
		self::respond(
			array(
				'job'  => Kashiwazaki_Next_Gen_Images_Job::summary( $job ),
				'busy' => false,
			)
		);
	}

	/**
	 * 一括処理の途中経過を、管理画面のどのページにも出す。
	 *
	 * @return void
	 */
	public static function render_job_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// 設定画面の中では、その画面自身が進捗を出す。
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['page'] ) && KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}
		$job = Kashiwazaki_Next_Gen_Images_Job::summary( Kashiwazaki_Next_Gen_Images_Job::get() );
		if ( ! $job || 'running' !== $job['state'] ) {
			return;
		}
		$url = add_query_arg(
			array(
				'page' => KASHIWAZAKI_NEXT_GEN_IMAGES_SLUG,
				'tab'  => 'bulk',
			),
			admin_url( 'admin.php' )
		);
		echo '<div class="notice notice-info kashiwazaki-next-gen-images-job-notice" id="kashiwazaki-next-gen-images-job-notice"><p><strong>' . esc_html( self::MENU_TITLE ) . '</strong></p>';
		echo '<div class="kashiwazaki-next-gen-images-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . esc_attr( (string) $job['percent'] ) . '"><div class="kashiwazaki-next-gen-images-progress-bar" style="width:' . esc_attr( (string) $job['percent'] ) . '%"></div></div>';
		echo '<p class="kashiwazaki-next-gen-images-status is-running">' . esc_html( $job['percent'] . '% — ' . $job['text'] ) . '</p>';
		echo '<p class="kashiwazaki-next-gen-images-meta" aria-hidden="true"></p>';
		echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( '詳しく見る', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</a></p></div>';
	}

	/**
	 * 配信テストを実行する。
	 *
	 * @return void
	 */
	public static function ajax_mime_test() {
		self::ajax_guard( 'manage_options' );
		$res = self::run_mime_test();
		$out = array();
		foreach ( array( 'webp', 'avif' ) as $f ) {
			$out[ $f ] = self::mime_state_label( $res[ $f ] ) . ( ! empty( $res[ $f . '_note' ] ) ? ' — ' . $res[ $f . '_note' ] : '' );
		}
		self::respond( $out );
	}

	/**
	 * 種類の指定を、画像フォルダの .htaccess に書き足して直す。
	 *
	 * @return void
	 */
	public static function ajax_mime_fix() {
		self::ajax_guard( 'manage_options' );
		$res = self::apply_mime_fix();
		self::respond( array( 'message' => $res['message'] ), ! empty( $res['ok'] ), ! empty( $res['ok'] ) ? 200 : 409 );
	}

	/**
	 * 画像フォルダの .htaccess に書き足した種類の指定を消す。
	 *
	 * @return void
	 */
	public static function ajax_mime_unfix() {
		self::ajax_guard( 'manage_options' );
		$res = self::remove_mime_fix();
		self::respond( array( 'message' => $res['message'] ), ! empty( $res['ok'] ), ! empty( $res['ok'] ) ? 200 : 409 );
	}

	/**
	 * 変換エンジンの動作確認をやり直す。
	 *
	 * @return void
	 */
	public static function ajax_engine_test() {
		self::ajax_guard( 'manage_options' );
		Kashiwazaki_Next_Gen_Images_Engine::support( true );
		self::respond( array( 'reload' => true ) );
	}

	/* ------------------------------------------------------------------ */
	/* メディアライブラリ                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * メディア一覧に列を足す。
	 *
	 * @param array $columns 列。
	 * @return array
	 */
	public static function add_media_column( $columns ) {
		$columns['kashiwazaki_next_gen_images'] = self::MENU_TITLE;
		return $columns;
	}

	/**
	 * メディア一覧の列の中身。
	 *
	 * @param string $column 列名。
	 * @param int    $id     添付ファイル ID。
	 * @return void
	 */
	public static function render_media_column( $column, $id ) {
		if ( 'kashiwazaki_next_gen_images' !== $column ) {
			return;
		}
		echo '<div class="kashiwazaki-next-gen-images-cell" data-id="' . esc_attr( (string) $id ) . '">';
		echo self::status_html( (int) $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 各部分は status_html() 内でエスケープ済み。
		echo '</div>';
	}

	/**
	 * 添付ファイルの編集画面・メディアモーダルに項目を足す。
	 *
	 * @param array   $fields フィールド。
	 * @param WP_Post $post   添付ファイル。
	 * @return array
	 */
	public static function attachment_fields( $fields, $post ) {
		if ( ! $post || ! Kashiwazaki_Next_Gen_Images_Converter::is_supported_attachment( $post->ID ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$fields['kashiwazaki_next_gen_images'] = array(
			'label' => self::MENU_TITLE,
			'input' => 'html',
			'html'  => '<div class="kashiwazaki-next-gen-images-cell" data-id="' . esc_attr( (string) $post->ID ) . '">' . self::status_html( $post->ID ) . '</div>',
		);
		return $fields;
	}

	/**
	 * 「変換しなかった理由」の表示名。
	 *
	 * @param string $code 理由コード（空なら、そもそも対象の形式が無い場合）。
	 * @return string
	 */
	private static function reason_label( $code ) {
		$labels = array(
			'larger'         => __( '変換なし（軽くならないため）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'animated'       => __( '変換なし（アニメーション画像）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'too_large'      => __( '変換なし（画素数が上限超過）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'memory'         => __( '変換できず（メモリ不足）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'icc'            => __( '変換なし（sRGB 以外の色設定）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'cmyk'           => __( '変換なし（CMYK 画像）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'lossless_avif'  => __( '変換なし（劣化なしの設定のため。このプラグインは PNG・GIF の AVIF を劣化なしで作れません）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'lossless_unavailable' => __( '変換なし（劣化なしの設定ですが、このサーバーは劣化なしの WebP を書き出せません）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'mime_mismatch'  => __( '変換なし（拡張子と中身が不一致）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'corrupt'        => __( '変換なし（画像として読めません）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'decode'         => __( '変換できず（読み込み失敗）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'unsupported'    => __( '変換なし（このサーバーが未対応）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'missing'        => __( '変換できず（元ファイルが無い）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'invalid_output' => __( '変換できず（出力の検証に失敗）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'engine_error'   => __( '変換できず（エンジンのエラー）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'write_failed'   => __( '変換できず（書き込み失敗）', 'wp-plugin-kashiwazaki-next-gen-images' ),
			'conflict'       => __( '変換なし（同名の別の画像があるため）', 'wp-plugin-kashiwazaki-next-gen-images' ),
		);
		if ( isset( $labels[ $code ] ) ) {
			return $labels[ $code ];
		}
		return __( '変換なし（作る形式がありません）', 'wp-plugin-kashiwazaki-next-gen-images' );
	}

	/**
	 * 1 枚分の状態表示（HTML）。ボタン付き。
	 *
	 * @param int $id 添付ファイル ID。
	 * @return string
	 */
	public static function status_html( $id ) {
		if ( ! Kashiwazaki_Next_Gen_Images_Converter::is_supported_attachment( $id ) ) {
			return '<span class="description">' . esc_html__( '対象外の形式', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';
		}
		$meta  = Kashiwazaki_Next_Gen_Images_Converter::get_meta( $id );
		$html  = '';
		$saved = 0;
		$have  = array();
		if ( ! empty( $meta['files'] ) ) {
			foreach ( $meta['files'] as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				foreach ( array( 'webp', 'avif' ) as $f ) {
					if ( isset( $entry[ $f ]['size'] ) ) {
						$have[ $f ] = true;
						$saved     += max( 0, (int) $entry['src_size'] - (int) $entry[ $f ]['size'] );
					}
				}
			}
		}
		if ( empty( $have ) ) {
			$label = '<span class="kashiwazaki-next-gen-images-badge">' . esc_html__( '未変換', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';
			if ( ! empty( $meta ) ) {
				$counts = array();
				foreach ( $meta['files'] as $entry ) {
					if ( is_array( $entry ) && ! empty( $entry['skip'] ) ) {
						foreach ( $entry['skip'] as $code ) {
							$counts[ $code ] = isset( $counts[ $code ] ) ? $counts[ $code ] + 1 : 1;
						}
					}
				}
				arsort( $counts );
				$top   = $counts ? (string) key( $counts ) : '';
				// 失敗の色は、記録の状態ではなく「変換できなかった」札が残っているかで決める（失敗した画像をもう一度処理して、前回の札をそのまま残したときも赤く出す）。
				$class = ( ( ! empty( $meta['state'] ) && 'failed' === $meta['state'] ) || Kashiwazaki_Next_Gen_Images_Converter::files_have_failed( $meta['files'], Kashiwazaki_Next_Gen_Images_Converter::active_formats() ) ) ? ' kashiwazaki-next-gen-images-badge-ng' : '';
				$label = '<span class="kashiwazaki-next-gen-images-badge' . $class . '">' . esc_html( self::reason_label( $top ) ) . '</span>';
			}
			$html .= $label;
		} else {
			foreach ( array( 'avif', 'webp' ) as $f ) {
				if ( isset( $have[ $f ] ) ) {
					$html .= '<span class="kashiwazaki-next-gen-images-badge kashiwazaki-next-gen-images-badge-ok">' . esc_html( strtoupper( $f ) ) . '</span> ';
				}
			}
			$html .= '<br><span class="description">' . esc_html( sprintf( /* translators: %s: size */ __( '合計 %s 削減', 'wp-plugin-kashiwazaki-next-gen-images' ), size_format( $saved ) ) ) . '</span>';
		}
		if ( ! empty( $have ) ) {
			// 一部の形式・サイズだけが変換できなかった（WebP はできて AVIF だけ失敗した、など）。
			if ( ! empty( $meta['files'] ) && Kashiwazaki_Next_Gen_Images_Converter::files_have_failed( $meta['files'], Kashiwazaki_Next_Gen_Images_Converter::active_formats() ) ) {
				$html .= '<br><span class="kashiwazaki-next-gen-images-badge kashiwazaki-next-gen-images-badge-ng">' . esc_html__( '一部のサイズで変換できず', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';
			}
			// まだ処理が要るサイズ・形式がある（時間切れで残った・設定を切り替えた・変換ファイルが消えた など。一括変換の対象と同じ規則）。
			if ( Kashiwazaki_Next_Gen_Images_Converter::needs_work( $id ) ) {
				$html .= '<br><span class="description">' . esc_html__( '一部のサイズが未処理', 'wp-plugin-kashiwazaki-next-gen-images' ) . '</span>';
			}
		}
		$html .= '<br><button type="button" class="button button-small kashiwazaki-next-gen-images-convert-button" data-id="' . esc_attr( (string) $id ) . '" data-force="' . ( empty( $have ) ? '0' : '1' ) . '">' . esc_html( empty( $have ) ? __( '今すぐ変換', 'wp-plugin-kashiwazaki-next-gen-images' ) : __( '再変換', 'wp-plugin-kashiwazaki-next-gen-images' ) ) . '</button>';
		return $html;
	}
}
