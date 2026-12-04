<?php
/**
 * Main plugin class: admin pages, logging, AJAX run loop.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RMGS_Plugin {

	const TITLE  = 'Rankmath AI SEO - Meta Title, Description, Alt Text, Description Updater';
	const FLAG   = 'is_rank_math_seo_updated'; // post meta: '1' = already done, skipped on the next run.
	const DB_VER = '3';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'maybe_upgrade' ) );
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );

		foreach ( array( 'stats', 'process_next', 'event', 'test', 'logs', 'clear_logs' ) as $a ) {
			add_action( 'wp_ajax_rmgs_' . $a, array( $this, 'ajax_' . $a ) );
		}

		new RMGS_Metabox();
	}

	/* =====================================================================
	 * Install / DB
	 * =================================================================== */

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'rmgs_logs';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'info',
				message text NULL,
				old_title text NULL,
				old_desc text NULL,
				new_title text NULL,
				new_desc text NULL,
				old_img_title text NULL,
				old_img_alt text NULL,
				new_img_title text NULL,
				new_img_alt text NULL,
				changes longtext NULL,
				PRIMARY KEY  (id),
				KEY status (status),
				KEY post_id (post_id),
				KEY created_at (created_at)
			) {$charset};"
		);

		update_option( 'rmgs_db_ver', self::DB_VER );

		// Settings live in one wp_options row. autoload = no keeps API keys out of the autoloaded set.
		if ( false === get_option( RMGS_Settings::OPT, false ) ) {
			add_option( RMGS_Settings::OPT, RMGS_Settings::defaults(), '', 'no' );
		} elseif ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( RMGS_Settings::OPT, false );
		}
	}

	public function maybe_upgrade() {
		if ( get_option( 'rmgs_db_ver' ) !== self::DB_VER ) {
			self::install();
		}
	}

	public function register_settings() {
		register_setting(
			'rmgs_group',
			RMGS_Settings::OPT,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'RMGS_Settings', 'sanitize' ),
				'default'           => RMGS_Settings::defaults(),
			)
		);
	}

	/* =====================================================================
	 * Admin page
	 * =================================================================== */

	public function menu() {
		add_menu_page(
			self::TITLE,
			self::TITLE,
			'manage_options',
			'rmgs',
			array( $this, 'render_page' ),
			'dashicons-chart-line',
			81
		);
	}

	public function assets( $hook ) {
		if ( 'toplevel_page_rmgs' !== $hook ) {
			return;
		}
		$url = plugin_dir_url( RMGS_FILE ) . 'assets/';
		wp_enqueue_style( 'rmgs-admin', $url . 'admin.css', array(), RMGS_VERSION );
		wp_enqueue_script( 'rmgs-admin', $url . 'admin.js', array(), RMGS_VERSION, true );
		wp_localize_script(
			'rmgs-admin',
			'RMGS',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'rmgs_nonce' ),
			)
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'run'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = array(
			'run'      => 'Run',
			'logs'     => 'Logs / History',
			'settings' => 'Settings',
			'metakey'  => 'Rank Math Meta Key Generate',
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'run';
		}
		$s = RMGS_Settings::get();
		?>
		<div class="wrap rmgs-wrap">
			<h1><?php echo esc_html( self::TITLE ); ?></h1>

			<?php if ( ! class_exists( 'RankMath' ) && ! defined( 'RANK_MATH_VERSION' ) ) : ?>
				<div class="notice notice-warning inline"><p>Rank Math doesn't appear to be active. The values are still saved to the Rank Math meta keys, but they will only be used once Rank Math is active.</p></div>
			<?php endif; ?>

			<h2 class="nav-tab-wrapper">
				<?php foreach ( $tabs as $k => $label ) : ?>
					<a class="nav-tab <?php echo $k === $tab ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=rmgs&tab=' . $k ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</h2>

			<?php
			if ( 'settings' === $tab ) {
				$this->render_settings( $s );
			} elseif ( 'logs' === $tab ) {
				$this->render_logs();
			} elseif ( 'metakey' === $tab ) {
				$this->render_metakey();
			} else {
				$this->render_run();
			}
			?>
		</div>
		<?php
	}

	/* ------------------------------ Settings tab ------------------------------ */

	private function render_settings( $s ) {
		$opt   = RMGS_Settings::OPT;
		$provs = RMGS_Settings::providers();
		$defs  = RMGS_Settings::field_defs();
		$types = RMGS_Settings::selectable_post_types();
		?>
		<form method="post" action="options.php" class="rmgs-card" id="rmgs-settings-form">
			<?php settings_fields( 'rmgs_group' ); ?>

			<h2 class="rmgs-h">1. AI provider &amp; API key</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="rmgs-provider">Use this AI</label></th>
					<td>
						<select id="rmgs-provider" name="<?php echo esc_attr( $opt ); ?>[provider]">
							<?php foreach ( $provs as $id => $p ) : ?>
								<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $s['provider'], $id ); ?>><?php echo esc_html( $p['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Each provider keeps its own key and model below. Only the selected one is used. Keys are saved in this plugin's row of the <code>wp_options</code> table (<code>rmgs_settings</code>).</p>
					</td>
				</tr>
			</table>

			<?php foreach ( $provs as $id => $p ) : ?>
				<?php
				$c      = $s['providers'][ $id ];
				$masked = '' !== $c['api_key'] ? '•••••••• saved (ends with ' . substr( $c['api_key'], -4 ) . ')' : 'Paste your ' . $p['label'] . ' API key';
				$name   = $opt . '[providers][' . $id . ']';
				?>
				<div class="rmgs-prov <?php echo $s['provider'] === $id ? 'active' : ''; ?>" data-provider="<?php echo esc_attr( $id ); ?>">
					<h3><?php echo esc_html( $p['label'] ); ?></h3>
					<p class="description"><?php echo esc_html( $p['note'] ); ?></p>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="rmgs-key-<?php echo esc_attr( $id ); ?>">API key</label></th>
							<td>
								<input type="password" id="rmgs-key-<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $name ); ?>[api_key]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $masked ); ?>">
								<p class="description">Get a key at <a href="<?php echo esc_url( $p['key_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( preg_replace( '#^https?://#', '', $p['key_url'] ) ); ?></a>. Leave blank to keep the saved key.</p>
								<?php if ( '' !== $c['api_key'] ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[clear_key]" value="1"> Remove the saved key</label>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><label>Model</label></th>
							<td>
								<select class="rmgs-model" name="<?php echo esc_attr( $name ); ?>[model]">
									<?php foreach ( $p['models'] as $mid => $mlabel ) : ?>
										<option value="<?php echo esc_attr( $mid ); ?>" <?php selected( $c['model'], $mid ); ?>><?php echo esc_html( $mlabel ); ?></option>
									<?php endforeach; ?>
									<option value="custom" <?php selected( $c['model'], 'custom' ); ?>>Custom model ID…</option>
								</select>
								<input type="text" class="regular-text rmgs-custom-model" name="<?php echo esc_attr( $name ); ?>[custom_model]" value="<?php echo esc_attr( $c['custom_model'] ); ?>" placeholder="exact model ID from the provider" style="<?php echo 'custom' === $c['model'] ? '' : 'display:none;'; ?>">
								<p class="description">Cheaper "mini / lite / nano" models are plenty for SEO text.</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label>Requests per minute</label></th>
							<td><input type="number" min="1" max="600" name="<?php echo esc_attr( $name ); ?>[rpm]" value="<?php echo esc_attr( $c['rpm'] ); ?>" class="small-text"></td>
						</tr>
						<tr>
							<th scope="row"><label>Requests per day</label></th>
							<td>
								<input type="number" min="0" name="<?php echo esc_attr( $name ); ?>[daily_limit]" value="<?php echo esc_attr( $c['daily_limit'] ); ?>" class="small-text">
								<p class="description">The run stops by itself at this number. <code>0</code> = no daily cap.<?php echo 'gemini' === $id ? ' The Gemini counter resets at midnight Pacific time.' : ''; ?></p>
							</td>
						</tr>
					</table>
				</div>
			<?php endforeach; ?>

			<h2 class="rmgs-h">2. What should the AI update?</h2>
			<p class="description">Everything ticked here is generated in <strong>one</strong> request per post, so extra fields cost almost no extra tokens. Unticked fields are never requested.</p>
			<div class="rmgs-checks">
				<?php foreach ( $defs as $k => $d ) : ?>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( $opt ); ?>[fields][<?php echo esc_attr( $k ); ?>]" value="1" <?php checked( ! empty( $s['fields'][ $k ] ) ); ?>>
						<?php echo esc_html( $d['label'] ); ?>
						<?php if ( 'slug' === $k ) : ?>
							<em class="rmgs-warn">changes the URL of published posts (WordPress adds a redirect from the old one)</em>
						<?php elseif ( 'focus_keyword' === $k ) : ?>
							<em class="rmgs-hint">replaces the existing focus keyword</em>
						<?php elseif ( $d['image'] ) : ?>
							<em class="rmgs-hint">only for posts that have a featured image</em>
						<?php endif; ?>
					</label>
				<?php endforeach; ?>
			</div>

			<h2 class="rmgs-h">3. Post types to update</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="rmgs-post-types">Post types</label></th>
					<td>
						<select id="rmgs-post-types" name="<?php echo esc_attr( $opt ); ?>[post_types][]" multiple size="<?php echo esc_attr( min( 8, max( 3, count( $types ) ) ) ); ?>" style="min-width:300px;">
							<?php foreach ( $types as $slug => $obj ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( in_array( $slug, $s['post_types'], true ) ); ?>><?php echo esc_html( $obj->labels->name . ' (' . $slug . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Hold Ctrl (Cmd on Mac) to select several. Only <strong>published</strong> items of these types are processed. Items whose <code><?php echo esc_html( self::FLAG ); ?></code> box is checked are skipped.</p>
					</td>
				</tr>
			</table>

			<h2 class="rmgs-h">4. Token saving</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="rmgs-max-chars">Characters of content sent</label></th>
					<td>
						<input type="number" min="300" max="6000" step="100" id="rmgs-max-chars" name="<?php echo esc_attr( $opt ); ?>[max_chars]" value="<?php echo esc_attr( $s['max_chars'] ); ?>" class="small-text">
						<p class="description">Only the first part of each post is sent (HTML, shortcodes and extra spaces are removed first). About 4 characters ≈ 1 token, so 1200 ≈ 300 tokens. The opening of a post is usually enough for SEO text. The answer size is capped automatically from the fields you ticked.</p>
					</td>
				</tr>
			</table>

			<h2 class="rmgs-h">5. Extra instructions for the AI <small>(optional)</small></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="rmgs-instr">Instructions</label></th>
					<td>
						<textarea id="rmgs-instr" name="<?php echo esc_attr( $opt ); ?>[instructions]" rows="5" class="large-text" maxlength="1000" placeholder="Example: This is an online CBD store. Use a persuasive, friendly tone. Meta titles should end with a call to action like &quot;Shop Now&quot; or &quot;Buy Now&quot;. Meta descriptions should mention free shipping. Focus keywords should be the product name plus its type."><?php echo esc_textarea( $s['instructions'] ); ?></textarea>
						<p class="description">Anything that helps the AI match your site: store or news site, tone, call-to-action words, keywords to prefer or avoid, language. It is added to every request (up to 1000 characters, so keep it short to save tokens).</p>
					</td>
				</tr>
			</table>

			<?php submit_button( 'Save settings' ); ?>
		</form>
		<?php
	}

	/* ------------------------------ Run tab ------------------------------ */

	private function render_run() {
		?>
		<div class="rmgs-card">
			<div class="rmgs-stats">
				<div><span id="rmgs-st-total">–</span><small>Published items (selected types)</small></div>
				<div><span id="rmgs-st-remaining">–</span><small>Still to update</small></div>
				<div><span id="rmgs-st-used">–</span><small>API requests today</small></div>
				<div><span id="rmgs-st-tokens">–</span><small>Tokens today (in / out)</small></div>
			</div>
			<p class="rmgs-using" id="rmgs-using">Loading settings…</p>

			<div class="rmgs-bar"><div id="rmgs-bar-fill"></div></div>
			<p id="rmgs-status" class="rmgs-status">Idle.</p>

			<p>
				<button type="button" class="button button-primary button-hero" id="rmgs-start">Start updating</button>
				<button type="button" class="button button-hero" id="rmgs-stop" disabled>Stop</button>
				<button type="button" class="button" id="rmgs-test">Test API connection</button>
			</p>
			<p class="description">Keep this page open while it runs: items are processed one at a time from your browser, within the limits on the Settings tab. You can stop at any time and continue later; finished items are marked and skipped.</p>

			<h3>Live log</h3>
			<div id="rmgs-live" class="rmgs-live" aria-live="polite"></div>
		</div>
		<?php
	}

	/* ------------------------------ Logs tab ------------------------------ */

	private function render_logs() {
		?>
		<div class="rmgs-card">
			<div class="rmgs-toolbar">
				<label for="rmgs-filter">Show:</label>
				<select id="rmgs-filter">
					<option value="">All</option>
					<option value="success">Success</option>
					<option value="error">Errors</option>
					<option value="warning">Warnings</option>
					<option value="info">Info</option>
				</select>
				<button type="button" class="button" id="rmgs-refresh">Refresh</button>
				<button type="button" class="button" id="rmgs-clear">Clear history</button>
				<span id="rmgs-count" class="description"></span>
			</div>
			<table class="widefat striped rmgs-table">
				<thead><tr><th style="width:140px">Time</th><th style="width:80px">Status</th><th style="width:220px">Post</th><th>Details</th></tr></thead>
				<tbody id="rmgs-logs-body"><tr><td colspan="4">Loading…</td></tr></tbody>
			</table>
			<div class="rmgs-pager">
				<button type="button" class="button" id="rmgs-prev">&laquo; Newer</button>
				<span id="rmgs-page"></span>
				<button type="button" class="button" id="rmgs-next">Older &raquo;</button>
			</div>
		</div>
		<?php
	}

	/* ------------------------------ Meta key tab ------------------------------ */

	private function render_metakey() {
		?>
		<div class="rmgs-card">
			<p>The AI updater marks every finished post with a <code><?php echo esc_html( self::FLAG ); ?></code> field and skips marked posts. This table checks which post types already have that field (an ACF field or a meta box from this plugin). For a post type where it is <strong>Not present</strong>, <em>Generate</em> adds a checkbox meta box named <code><?php echo esc_html( self::FLAG ); ?></code> to its edit screen, so you can see (and untick) the status of each post.</p>

			<div class="rmgs-toolbar">
				<button type="button" class="button" id="rmgs-mk-pick">Tick all "Not present"</button>
				<button type="button" class="button button-primary" id="rmgs-mk-generate">Generate for ticked</button>
				<button type="button" class="button" id="rmgs-mk-refresh">Refresh</button>
				<span id="rmgs-mk-msg" class="description"></span>
			</div>

			<table class="widefat striped rmgs-table">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" id="rmgs-mk-all" aria-label="Select all"></td>
						<th>Post type</th>
						<th style="width:100px">Published</th>
						<th style="width:140px">Marked updated</th>
						<th style="width:280px">Status</th>
						<th style="width:140px">Action</th>
					</tr>
				</thead>
				<tbody id="rmgs-mk-body"><tr><td colspan="6">Loading…</td></tr></tbody>
			</table>
		</div>
		<?php
	}

	/* =====================================================================
	 * Logging
	 * =================================================================== */

	private function log( $status, $message, $post_id = 0, $changes = null ) {
		global $wpdb;
		$wpdb->insert(
			self::table(),
			array(
				'created_at' => current_time( 'mysql', true ),
				'post_id'    => (int) $post_id,
				'status'     => $status,
				'message'    => $message,
				'changes'    => $changes ? wp_json_encode( $changes ) : null,
			)
		);
	}

	/* =====================================================================
	 * AJAX helpers
	 * =================================================================== */

	public static function guard() {
		check_ajax_referer( 'rmgs_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
		}
	}

	private function usage_date( $pid ) {
		if ( 'gemini' === $pid ) {
			return wp_date( 'Y-m-d', null, new DateTimeZone( 'America/Los_Angeles' ) ); // Google's quota day.
		}
		return wp_date( 'Y-m-d' );
	}

	private function usage_today( $pid ) {
		$all = get_option( 'rmgs_usage', array() );
		$all = is_array( $all ) ? $all : array();
		$u   = ( isset( $all[ $pid ] ) && is_array( $all[ $pid ] ) ) ? $all[ $pid ] : array();
		$d   = $this->usage_date( $pid );
		if ( ! isset( $u['date'] ) || $u['date'] !== $d ) {
			$u = array( 'date' => $d, 'count' => 0, 'tin' => 0, 'tout' => 0 );
		}
		return $u;
	}

	private function save_usage( $pid, $u ) {
		$all = get_option( 'rmgs_usage', array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $pid ] = $u;
		update_option( 'rmgs_usage', $all, false );
	}

	private function count_request( $pid ) {
		$u = $this->usage_today( $pid );
		$u['count']++;
		$this->save_usage( $pid, $u );
	}

	private function count_tokens( $pid, $tin, $tout ) {
		$u         = $this->usage_today( $pid );
		$u['tin']  += (int) $tin;
		$u['tout'] += (int) $tout;
		$this->save_usage( $pid, $u );
	}

	private function interval( $conf ) {
		return ( 60 / max( 1, (int) $conf['rpm'] ) ) + 0.3;
	}

	private function query_args( $s, $exclude = array() ) {
		return array(
			'post_type'      => $s['post_types'],
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'post__not_in'   => array_map( 'absint', (array) $exclude ),
			'meta_query'     => array(
				'relation' => 'OR',
				array(
					'key'     => self::FLAG,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => self::FLAG,
					'value'   => '1',
					'compare' => '!=',
				),
			),
		);
	}

	/* =====================================================================
	 * AJAX: stats / events / test
	 * =================================================================== */

	public function ajax_stats() {
		self::guard();
		$s    = RMGS_Settings::get();
		$pid  = $s['provider'];
		$conf = $s['providers'][ $pid ];
		$prov = RMGS_Settings::providers();

		$total = 0;
		foreach ( $s['post_types'] as $pt ) {
			$c = wp_count_posts( $pt );
			if ( $c && isset( $c->publish ) ) {
				$total += (int) $c->publish;
			}
		}

		$q = new WP_Query( array_merge( $this->query_args( $s ), array( 'no_found_rows' => false ) ) );
		$u = $this->usage_today( $pid );

		wp_send_json_success(
			array(
				'total'        => $total,
				'remaining'    => (int) $q->found_posts,
				'used_today'   => (int) $u['count'],
				'daily_limit'  => (int) $conf['daily_limit'],
				'tokens_in'    => (int) $u['tin'],
				'tokens_out'   => (int) $u['tout'],
				'rpm'          => (int) $conf['rpm'],
				'provider'     => $prov[ $pid ]['label'],
				'model'        => RMGS_Settings::model_of( $conf, $pid ),
				'fields'       => $this->field_labels( $s ),
				'has_key'      => '' !== $conf['api_key'],
			)
		);
	}

	private function field_labels( $s ) {
		$out = array();
		foreach ( RMGS_Settings::field_defs() as $k => $d ) {
			if ( ! empty( $s['fields'][ $k ] ) ) {
				$out[] = $d['label'];
			}
		}
		return $out;
	}

	public function ajax_event() {
		self::guard();
		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$msg  = isset( $_POST['message'] ) ? sanitize_text_field( wp_unslash( $_POST['message'] ) ) : '';

		$map = array(
			'start'  => array( 'info', 'Run started.' ),
			'stop'   => array( 'info', 'Run stopped.' ),
			'finish' => array( 'info', 'Run finished.' ),
			'pause'  => array( 'warning', 'Run paused.' ),
		);
		if ( isset( $map[ $type ] ) ) {
			$this->log( $map[ $type ][0], trim( $map[ $type ][1] . ' ' . $msg ) );
		}
		wp_send_json_success();
	}

	public function ajax_test() {
		self::guard();
		$s     = RMGS_Settings::get();
		$pid   = $s['provider'];
		$conf  = $s['providers'][ $pid ];
		$prov  = RMGS_Settings::providers();
		$model = RMGS_Settings::model_of( $conf, $pid );

		if ( '' === $conf['api_key'] ) {
			wp_send_json_success( array( 'ok' => false, 'message' => 'No API key saved for ' . $prov[ $pid ]['label'] . '. Add it in the Settings tab.' ) );
		}

		update_option( 'rmgs_last_call', microtime( true ), false );
		$this->count_request( $pid );
		$r = RMGS_AI::generate( $s, 'Reply with JSON: {"seo_title":"OK"}', array( 'seo_title' ) );
		$this->count_tokens( $pid, $r['tin'], $r['tout'] );

		$label = $prov[ $pid ]['label'] . ' / ' . $model;
		if ( $r['ok'] ) {
			$this->log( 'info', 'Connection test passed (' . $label . ').' );
			wp_send_json_success( array( 'ok' => true, 'message' => 'Connection OK. ' . $label . ' responded.' ) );
		}
		$this->log( 'error', 'Connection test failed (' . $label . '): ' . $r['error'] );
		wp_send_json_success( array( 'ok' => false, 'message' => 'Connection failed (' . $label . '): ' . $r['error'] ) );
	}

	/* =====================================================================
	 * AJAX: process ONE post
	 * =================================================================== */

	public function ajax_process_next() {
		self::guard();
		$s       = RMGS_Settings::get();
		$exclude = isset( $_POST['exclude'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['exclude'] ) ) : array(); // phpcs:ignore

		if ( get_transient( 'rmgs_lock' ) ) {
			wp_send_json_success( array( 'status' => 'wait', 'seconds' => 3, 'message' => 'Another request is still running…' ) );
		}
		set_transient( 'rmgs_lock', 1, 150 );
		$result = $this->process_one( $s, $exclude );
		delete_transient( 'rmgs_lock' );

		$pid               = $s['provider'];
		$result['next_in'] = $this->interval( $s['providers'][ $pid ] );
		wp_send_json_success( $result );
	}

	private function process_one( $s, $exclude ) {
		$pid   = $s['provider'];
		$conf  = $s['providers'][ $pid ];
		$prov  = RMGS_Settings::providers();
		$label = $prov[ $pid ]['label'];
		$model = RMGS_Settings::model_of( $conf, $pid );
		$defs  = RMGS_Settings::field_defs();

		if ( '' === $conf['api_key'] ) {
			return array( 'status' => 'fatal', 'message' => 'No API key saved for ' . $label . '. Add it in the Settings tab.' );
		}

		$on = array();
		foreach ( $defs as $k => $d ) {
			if ( ! empty( $s['fields'][ $k ] ) ) {
				$on[] = $k;
			}
		}
		if ( ! $on ) {
			return array( 'status' => 'fatal', 'message' => 'No fields are ticked in "What should the AI update?" (Settings tab).' );
		}

		// Daily guard.
		$u     = $this->usage_today( $pid );
		$limit = (int) $conf['daily_limit'];
		if ( $limit > 0 && (int) $u['count'] >= $limit ) {
			$msg = 'Daily limit reached (' . (int) $u['count'] . '/' . $limit . ' ' . $label . ' requests). Continue tomorrow or raise the limit.';
			$this->log( 'warning', $msg );
			return array( 'status' => 'daily_limit', 'message' => $msg );
		}

		// Per-minute guard.
		$interval = $this->interval( $conf );
		$elapsed  = microtime( true ) - (float) get_option( 'rmgs_last_call', 0 );
		if ( $elapsed < $interval ) {
			return array( 'status' => 'wait', 'seconds' => round( $interval - $elapsed, 1 ), 'message' => 'Waiting to respect the per-minute limit…' );
		}

		// Next post.
		$q = new WP_Query( $this->query_args( $s, $exclude ) );
		if ( empty( $q->posts ) ) {
			return array( 'status' => 'done', 'message' => 'No more items to update.' );
		}
		$post_id = (int) $q->posts[0];
		$post    = get_post( $post_id );
		$title   = html_entity_decode( wp_strip_all_tags( get_the_title( $post ) ), ENT_QUOTES, 'UTF-8' );

		// Featured image (only if an image field is ticked).
		$needs_image = false;
		foreach ( $on as $k ) {
			if ( $defs[ $k ]['image'] ) {
				$needs_image = true;
			}
		}
		$thumb_id = 0;
		if ( $needs_image ) {
			$thumb_id = (int) get_post_thumbnail_id( $post_id );
			if ( $thumb_id && ! wp_attachment_is_image( $thumb_id ) ) {
				$thumb_id = 0;
			}
		}

		// Fields to request for THIS post.
		$want = array();
		foreach ( $on as $k ) {
			if ( $defs[ $k ]['image'] && ! $thumb_id ) {
				continue;
			}
			$want[ $k ] = $defs[ $k ];
		}
		if ( ! $want ) {
			$this->log( 'info', 'Skipped: only image fields are ticked and this post has no featured image.', $post_id );
			return array( 'status' => 'skipped', 'post_id' => $post_id, 'post_title' => $title, 'message' => 'No featured image (only image fields are ticked).' );
		}

		$content = $this->plain_content( $post, (int) $s['max_chars'] );
		if ( '' === trim( $title . $content ) ) {
			$this->log( 'error', 'Skipped: post has no title or content.', $post_id );
			return array( 'status' => 'error', 'post_id' => $post_id, 'post_title' => $title, 'message' => 'Post has no title or content.' );
		}

		// Old values (for the history log).
		$old = array();
		foreach ( array_keys( $want ) as $k ) {
			switch ( $k ) {
				case 'meta_title':
					$old[ $k ] = (string) get_post_meta( $post_id, 'rank_math_title', true );
					break;
				case 'meta_description':
					$old[ $k ] = (string) get_post_meta( $post_id, 'rank_math_description', true );
					break;
				case 'slug':
					$old[ $k ] = (string) $post->post_name;
					break;
				case 'focus_keyword':
					$old[ $k ] = (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true );
					break;
				case 'img_title':
					$old[ $k ] = (string) get_post_field( 'post_title', $thumb_id );
					break;
				case 'img_alt':
					$old[ $k ] = (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
					break;
				case 'img_desc':
					$old[ $k ] = (string) get_post_field( 'post_content', $thumb_id );
					break;
			}
		}

		$keys = array();
		foreach ( $want as $d ) {
			$keys[] = $d['key'];
		}

		$existing_kw = trim( explode( ',', (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) )[0] );
		$ptype       = get_post_type_object( $post->post_type );
		$prompt      = $this->build_prompt( $want, $title, $content, $existing_kw, $s['instructions'], $ptype ? $ptype->labels->singular_name : $post->post_type );

		update_option( 'rmgs_last_call', microtime( true ), false );
		$this->count_request( $pid );
		$r = RMGS_AI::generate( $s, $prompt, $keys );
		$this->count_tokens( $pid, $r['tin'], $r['tout'] );
		$tok = ' [' . $label . ' / ' . $model . ', tokens in/out: ' . (int) $r['tin'] . '/' . (int) $r['tout'] . ']';

		if ( ! $r['ok'] ) {
			$code = (int) $r['code'];
			$err  = $r['error'];

			if ( 429 === $code ) {
				if ( 'gemini' !== $pid && preg_match( '/insufficient_quota|exceeded your current quota|billing|balance/i', $err ) ) {
					$this->log( 'error', $label . ' says the account has no quota/balance left: ' . $err, $post_id );
					return array( 'status' => 'fatal', 'message' => $label . ' says the account has no quota/balance left: ' . $err );
				}
				if ( preg_match( '/per\s*day|PerDay|daily/i', $err ) ) {
					$this->log( 'warning', $label . ' daily quota exhausted: ' . $err, $post_id );
					return array( 'status' => 'daily_limit', 'message' => $label . ' daily quota exhausted: ' . $err );
				}
				$this->log( 'warning', 'Rate limited by ' . $label . ' (429): ' . $err, $post_id );
				return array( 'status' => 'rate_limited', 'seconds' => 65, 'message' => 'Rate limited by ' . $label . ' (429). Waiting a minute…' );
			}

			if ( in_array( $code, array( 401, 402, 403, 404 ), true ) || ( 400 === $code && stripos( $err, 'API key' ) !== false ) ) {
				$this->log( 'error', $label . ' rejected the request (HTTP ' . $code . '): ' . $err, $post_id );
				return array( 'status' => 'fatal', 'message' => $label . ' rejected the request (HTTP ' . $code . '): ' . $err );
			}

			$this->log( 'error', $label . ' error' . ( $code ? ' (HTTP ' . $code . ')' : '' ) . ': ' . $err . $tok, $post_id );
			return array( 'status' => 'error', 'post_id' => $post_id, 'post_title' => $title, 'message' => $err );
		}

		// ---------- apply the results ----------
		$data    = $r['data'];
		$changes = array();
		$att     = array( 'ID' => $thumb_id ); // attachment fields collected for one wp_update_post().

		foreach ( $want as $k => $d ) {
			$val = $this->trim_to( isset( $data[ $d['key'] ] ) ? $data[ $d['key'] ] : '', $d['limit'] );
			if ( '' === $val ) {
				continue;
			}

			switch ( $k ) {
				case 'meta_title':
					update_post_meta( $post_id, 'rank_math_title', $val );
					break;
				case 'meta_description':
					update_post_meta( $post_id, 'rank_math_description', $val );
					break;
				case 'focus_keyword':
					update_post_meta( $post_id, 'rank_math_focus_keyword', $val );
					break;
				case 'slug':
					$new_slug = trim( mb_substr( sanitize_title( $val ), 0, 60 ), '-' );
					if ( '' === $new_slug || $new_slug === $post->post_name ) {
						continue 2;
					}
					wp_update_post( array( 'ID' => $post_id, 'post_name' => $new_slug ) );
					$val = (string) get_post_field( 'post_name', $post_id ); // WordPress may have made it unique.
					break;
				case 'img_title':
					$att['post_title'] = $val;
					break;
				case 'img_desc':
					$att['post_content'] = $val;
					break;
				case 'img_alt':
					update_post_meta( $thumb_id, '_wp_attachment_image_alt', $val );
					break;
			}

			$changes[] = array( 'label' => $d['label'], 'old' => $old[ $k ], 'new' => $val );
		}

		if ( $thumb_id && count( $att ) > 1 ) {
			wp_update_post( $att );
		}

		if ( ! $changes ) {
			$this->log( 'error', 'The AI returned no usable values.' . $tok, $post_id );
			return array( 'status' => 'error', 'post_id' => $post_id, 'post_title' => $title, 'message' => 'The AI returned no usable values.' );
		}

		// Mark as done so the next run skips this post.
		if ( function_exists( 'update_field' ) ) {
			update_field( self::FLAG, 1, $post_id ); // ACF true/false field, if present.
		}
		update_post_meta( $post_id, self::FLAG, 1 );

		$names = array();
		foreach ( $changes as $c ) {
			$names[] = $c['label'];
		}
		$this->log( 'success', 'Updated: ' . implode( ', ', $names ) . '.' . $tok, $post_id, $changes );

		$live = array();
		foreach ( $changes as $c ) {
			$live[] = array( 'label' => $c['label'], 'new' => $c['new'] );
		}

		return array(
			'status'     => 'success',
			'post_id'    => $post_id,
			'post_title' => $title,
			'changes'    => $live,
		);
	}

	/* =====================================================================
	 * Prompt + text helpers
	 * =================================================================== */

	/**
	 * Compact prompt: only the requested keys, short rules, trimmed content.
	 */
	private function build_prompt( $want, $title, $content, $existing_kw, $instructions, $type_label ) {
		$lines   = array();
		$lines[] = 'Write SEO metadata for the web page below. Reply with ONLY a JSON object with exactly these keys:';
		foreach ( $want as $d ) {
			$lines[] = '- ' . $d['key'] . ': ' . $d['rule'];
		}
		$lines[] = 'Rules: same language as the page; use only facts from the page; no emojis, no clickbait, no quotation marks around values, no site name.';

		$has_text = isset( $want['meta_title'] ) || isset( $want['meta_description'] );
		if ( $has_text && isset( $want['focus_keyword'] ) ) {
			$lines[] = 'Use the focus_keyword naturally in seo_title and seo_description.';
		} elseif ( $has_text && '' !== $existing_kw ) {
			$lines[] = 'Use the focus keyword "' . $existing_kw . '" naturally in the SEO text if it fits.';
		}

		$instructions = trim( (string) $instructions );
		if ( '' !== $instructions ) {
			$lines[] = 'Site owner instructions (follow them): ' . preg_replace( '/\s+/u', ' ', $instructions );
		}

		$lines[] = 'TYPE: ' . $type_label;
		$lines[] = 'TITLE: ' . $title;
		$lines[] = 'CONTENT: ' . $content;
		return implode( "\n", $lines );
	}

	private function plain_content( $post, $max ) {
		$c = trim( $post->post_excerpt . ' ' . strip_shortcodes( $post->post_content ) );
		$c = wp_strip_all_tags( $c );
		$c = html_entity_decode( $c, ENT_QUOTES, 'UTF-8' );
		$c = trim( preg_replace( '/\s+/u', ' ', $c ) );
		return mb_substr( $c, 0, max( 300, (int) $max ) );
	}

	private function trim_to( $text, $limit ) {
		$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $text ) ) );
		$text = preg_replace( '/^["\'“”‘’\s]+|["\'“”‘’\s]+$/u', '', $text );
		if ( mb_strlen( $text ) <= $limit ) {
			return $text;
		}
		$cut  = mb_substr( $text, 0, $limit );
		$next = mb_substr( $text, $limit, 1 );
		if ( ' ' !== $next ) {
			$pos = mb_strrpos( $cut, ' ' );
			if ( false !== $pos && $pos > $limit * 0.6 ) {
				$cut = mb_substr( $cut, 0, $pos );
			}
		}
		return rtrim( $cut, " ,;:-–—." );
	}

	/* =====================================================================
	 * AJAX: logs
	 * =================================================================== */

	public function ajax_logs() {
		self::guard();
		global $wpdb;

		$table  = self::table();
		$page   = isset( $_POST['page'] ) ? max( 1, absint( $_POST['page'] ) ) : 1;
		$status = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$per    = 20;
		$offset = ( $page - 1 ) * $per;

		if ( '' !== $status ) {
			$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) ); // phpcs:ignore
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", $status, $per, $offset ) ); // phpcs:ignore
		} else {
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore
			$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $per, $offset ) ); // phpcs:ignore
		}

		$out = array();
		foreach ( (array) $rows as $r ) {
			$pid     = (int) $r->post_id;
			$changes = $r->changes ? json_decode( $r->changes, true ) : null;

			if ( ! is_array( $changes ) ) { // rows written by version 1 / 1.1.
				$changes = array();
				$legacy  = array(
					array( 'Rank Math meta title', $r->old_title, $r->new_title ),
					array( 'Rank Math meta description', $r->old_desc, $r->new_desc ),
					array( 'Featured image title', $r->old_img_title, $r->new_img_title ),
					array( 'Featured image alt text', $r->old_img_alt, $r->new_img_alt ),
				);
				foreach ( $legacy as $l ) {
					if ( null !== $l[2] && '' !== $l[2] ) {
						$changes[] = array( 'label' => $l[0], 'old' => (string) $l[1], 'new' => (string) $l[2] );
					}
				}
			}

			$out[] = array(
				'time'       => get_date_from_gmt( $r->created_at, 'Y-m-d H:i:s' ),
				'status'     => $r->status,
				'post_id'    => $pid,
				'post_title' => $pid ? get_the_title( $pid ) : '',
				'edit_url'   => $pid ? get_edit_post_link( $pid, 'raw' ) : '',
				'message'    => $r->message,
				'changes'    => $changes,
			);
		}

		wp_send_json_success(
			array(
				'rows'  => $out,
				'total' => $total,
				'page'  => $page,
				'pages' => max( 1, (int) ceil( $total / $per ) ),
			)
		);
	}

	public function ajax_clear_logs() {
		self::guard();
		global $wpdb;
		$wpdb->query( 'TRUNCATE TABLE ' . self::table() ); // phpcs:ignore
		wp_send_json_success();
	}
}
