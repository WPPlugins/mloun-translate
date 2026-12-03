<?php
/**
 * Front-end translation editor.
 *
 * The editor never rewrites markup server-side. It ships the strings that were
 * produced for this page together with their translations, and the browser
 * matches rendered text nodes against that payload. Saving writes to the
 * dictionary and patches the DOM in place.
 *
 * @package MlounTranslate
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class MLOUNTR_Editor
 */
class MLOUNTR_Editor {

	/**
	 * Whether the editor is enabled for this request.
	 *
	 * @var bool
	 */
	private static $active = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'detect' ), 1 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 99 );
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 5 );
	}

	/**
	 * Detect ?mt_edit=1 and validate capability.
	 */
	public static function detect() {
		if ( empty( $_GET['mlountr_edit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! self::can_edit() ) {
			return;
		}

		$targets = MLOUNTR_Languages::targets();
		if ( ! $targets ) {
			return;
		}

		// Editor requested on the default language: bounce to the first target.
		if ( MLOUNTR_Languages::is_default( MLOUNTR_Router::current() ) ) {
			$url = MLOUNTR_Router::url_for( $targets[0] );
			$url = add_query_arg( 'mlountr_edit', '1', $url );
			wp_safe_redirect( $url );
			exit;
		}

		self::$active = true;
		MLOUNTR_Router::set_editor( true );
		// Re-parse the URI now that this request is known to be an editor page.
		MLOUNTR_Router::redetect();
	}

	/**
	 * Capability check.
	 *
	 * @return bool
	 */
	public static function can_edit() {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Admin bar entry.
	 *
	 * @param WP_Admin_Bar $bar Bar.
	 */
	public static function admin_bar( $bar ) {
		if ( ! self::can_edit() || is_admin() ) {
			return;
		}
		$targets = MLOUNTR_Languages::targets();
		if ( ! $targets ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'mt-editor',
				'title' => '<span class="ab-icon dashicons dashicons-translation" style="top:2px"></span> Mloun Translate',
				'href'  => add_query_arg( 'mlountr_edit', '1', MLOUNTR_Router::url_for( $targets[0] ) ),
			)
		);

		foreach ( $targets as $code ) {
			$bar->add_node(
				array(
					'parent' => 'mt-editor',
					'id'     => 'mt-editor-' . $code,
					'title'  => sprintf(
						/* translators: %s: language name */
						__( 'Translate into %s', 'mloun-translate' ),
						MLOUNTR_Languages::native( $code )
					),
					'href'   => add_query_arg( 'mlountr_edit', '1', MLOUNTR_Router::url_for( $code ) ),
				)
			);
		}

		$bar->add_node(
			array(
				'parent' => 'mt-editor',
				'id'     => 'mt-editor-manage',
				'title'  => __( 'Translation manager', 'mloun-translate' ),
				'href'   => admin_url( 'admin.php?page=mloun-translate' ),
			)
		);
	}

	/**
	 * Enqueue editor assets.
	 */
	public static function assets() {
		if ( ! self::$active ) {
			return;
		}
		wp_enqueue_style(
			'mt-editor',
			MLOUNTR_URL . 'assets/css/editor.css',
			array(),
			MLOUNTR_VERSION
		);
		// The image picker is self-contained; loading wp.media here only pulled
		// in admin UI styles the theme could fight with.

		wp_enqueue_script(
			'mt-editor',
			MLOUNTR_URL . 'assets/js/editor.js',
			array(),
			MLOUNTR_VERSION,
			true
		);
	}

	/**
	 * Print payload and UI shell.
	 */
	public static function footer() {
		if ( ! self::$active ) {
			return;
		}

		$seen    = MLOUNTR_Translator::seen();
		$targets = MLOUNTR_Languages::targets();
		$maps    = array();
		foreach ( $targets as $code ) {
			$maps[ $code ] = MLOUNTR_Store::map( $code );
		}
		$entries = array();
		foreach ( $seen as $source => $row ) {
			$hash = MLOUNTR_Store::hash( $source );
			$tr   = array();
			foreach ( $targets as $code ) {
				$tr[ $code ] = isset( $maps[ $code ][ $hash ] ) ? (string) $maps[ $code ][ $hash ] : '';
			}
			$current     = MLOUNTR_Router::current();
			$entries[]   = array(
				's'  => $source,
				't'  => isset( $tr[ $current ] ) ? $tr[ $current ] : (string) $row['t'],
				'c'  => (string) $row['c'],
				'tr' => $tr,
			);
		}

		$stats = MLOUNTR_Store::stats( MLOUNTR_Router::current() );

		$data = array(
			'restUrl'   => esc_url_raw( rest_url( 'mloun-translate/v1/' ) ),
			'mediaUrl'  => esc_url_raw( rest_url( 'wp/v2/media' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'lang'      => MLOUNTR_Router::current(),
			'defaultLang' => MLOUNTR_Languages::default_code(),
			'langName'  => MLOUNTR_Languages::native( MLOUNTR_Router::current() ),
			'languages' => array_map(
				function ( $code ) {
					return array(
						'code'   => $code,
						'name'   => MLOUNTR_Languages::native( $code ),
						'url'    => add_query_arg( 'mlountr_edit', '1', MLOUNTR_Router::url_for( $code ) ),
						'active' => $code === MLOUNTR_Router::current(),
					);
				},
				MLOUNTR_Languages::targets()
			),
			'entries'   => $entries,
			'blocks'    => MLOUNTR_Translator::blocks(),
			'stats'     => $stats,
			'adminUrl'  => admin_url( 'admin.php?page=mloun-translate' ),
			'autoTranslate' => (bool) MLOUNTR_Languages::get( 'auto_provider' ),
			'editMode'  => (string) MLOUNTR_Languages::get( 'edit_mode' ) ?: 'pencil',
			'translateNumbers' => ! empty( MLOUNTR_Languages::get( 'translate_numbers' ) ),
			'images'    => true,
			'mediaTitle' => __( 'Choose image', 'mloun-translate' ),
			'mediaBtn'  => __( 'Use this image', 'mloun-translate' ),
		);
		?>
		<!--MTEDS-->
		<div id="mt-editor-root" class="mt-editor-root" data-boot="<?php echo esc_attr( base64_encode( (string) wp_json_encode( $data ) ) ); ?>">
			<div class="mt-bar">
				<span class="mt-bar-brand">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 5h7M7 5c0 5-2 8-4 9"/><path d="M5 9c1 2 3 4 5 5"/><path d="m13 20 4-11 4 11"/><path d="M14.5 16h5"/></svg>
					Mloun Translate
				</span>
				<span class="mt-bar-lang" id="mt-bar-lang"><?php echo esc_html( MLOUNTR_Languages::native( MLOUNTR_Router::current() ) ); ?></span>
				<span class="mt-bar-sep"></span>
				<button type="button" class="mt-btn" id="mt-toggle-scan"><?php esc_html_e( 'Scan mode', 'mloun-translate' ); ?></button>
				<button type="button" class="mt-btn" id="mt-auto" <?php echo MLOUNTR_Languages::get( 'auto_provider' ) ? '' : 'disabled'; ?>><?php esc_html_e( 'Auto translate page', 'mloun-translate' ); ?></button>
				<span class="mt-bar-stat" id="mt-stat"></span>
				<span class="mt-bar-spacer"></span>
				<a class="mt-btn mt-btn-ghost" href="<?php echo esc_url( admin_url( 'admin.php?page=mloun-translate' ) ); ?>"><?php esc_html_e( 'Manager', 'mloun-translate' ); ?></a>
				<button type="button" class="mt-btn mt-btn-exit" id="mt-exit"><?php esc_html_e( 'Exit editor', 'mloun-translate' ); ?></button>
			</div>
			<div class="mt-panel" id="mt-panel" hidden>
				<div class="mt-panel-head">
					<span class="mt-panel-title"><?php esc_html_e( 'Translate', 'mloun-translate' ); ?></span>
					<span class="mt-panel-ctx" id="mt-ctx"></span>
					<span role="button" tabindex="0" class="mt-x" id="mt-x">&times;</span>
				</div>
				<label class="mt-label"><?php esc_html_e( 'Source', 'mloun-translate' ); ?></label>
				<div class="mt-source" id="mt-source"></div>
				<div id="mt-fields"></div>
				<div class="mt-panel-foot">
					<span class="mt-hint">Ctrl/⌘ + Enter</span>
					<button type="button" class="mt-btn mt-btn-primary" id="mt-save"><?php esc_html_e( 'Save', 'mloun-translate' ); ?></button>
				</div>
			</div>
			<div class="mt-panel mt-imgpanel" id="mt-imgpanel" hidden>
				<div class="mt-panel-head">
					<span class="mt-panel-title"><?php esc_html_e( 'Image', 'mloun-translate' ); ?></span>
					<span class="mt-panel-ctx" id="mt-img-ctx"></span>
				</div>
					<div class="mt-img-tabs">
						<span class="mt-img-tab is-on" id="mt-tab-img" role="button" tabindex="0"><?php esc_html_e( 'Image', 'mloun-translate' ); ?></span>
						<span class="mt-img-tab" id="mt-tab-alt" role="button" tabindex="0"><?php esc_html_e( 'ALT text', 'mloun-translate' ); ?></span>
					</div>
					<div id="mt-alt-sec" class="mt-alt-row" hidden>
						<div class="mt-alt-head">
							<label><?php esc_html_e( 'ALT text', 'mloun-translate' ); ?></label>
							<span class="mt-btn mt-btn-sm" id="mt-img-alt-save" role="button" tabindex="0"><?php esc_html_e( 'Save all', 'mloun-translate' ); ?></span>
						</div>
						<div class="mt-alt-rows" id="mt-alt-rows"></div>
					</div>
				<div id="mt-img-sec"><div id="mt-img-fields"></div></div>
				<span role="button" tabindex="0" class="mt-x" id="mt-img-x">&times;</span>
				<p class="mt-img-hint">选择图片后立即保存，只影响当前编辑的语言；退出编辑回到前台即可看到。</p>
			</div>
			<div class="mt-panel mt-seopanel" id="mt-seopanel" hidden>
				<div class="mt-panel-head">
					<span class="mt-panel-title">SEO 标题 / 描述</span>
					<span class="mt-panel-ctx" id="mt-seo-ctx"></span>
					<span role="button" tabindex="0" class="mt-x" id="mt-seo-x">&times;</span>
				</div>
				<p class="mt-seo-hint">每种语言单独设置 <code>&lt;title&gt;</code> 与 meta description。留空则该语言自动使用翻译后的页面标题；默认语言保持网站原有设置。</p>
				<div id="mt-seo-fields"></div>
				<div class="mt-panel-foot">
					<span class="mt-hint">建议：标题 ≤ 60 字符，描述 ≤ 160 字符</span>
					<button type="button" class="mt-btn mt-btn-primary" id="mt-seo-save">保存</button>
				</div>
			</div>
			<div class="mt-toast" id="mt-toast" hidden></div>

			<div class="mt-picker" id="mt-picker" hidden>
				<div class="mt-picker-head">
					<input type="search" id="mt-picker-search" placeholder="搜索图片…" autocomplete="off" />
					<label class="mt-picker-upload">上传<input type="file" id="mt-picker-file" accept="image/*" hidden /></label>
					<button type="button" class="mt-picker-x" id="mt-picker-x" aria-label="关闭">&times;</span>
				</div>
				<div class="mt-picker-grid" id="mt-picker-grid"></div>
			</div>
		</div>
		<!--MTEDE-->
		<?php
	}
}
