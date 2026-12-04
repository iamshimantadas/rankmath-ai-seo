<?php
/**
 * "Rank Math Meta Key" tab: checks every post type for the `is_rank_math_seo_updated` field and
 * can create a native meta box (a checkbox) for the post types that don't have it yet.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RMGS_Metabox {

	const TYPES_OPT = 'rmgs_metabox_types'; // post types that got a meta box from this plugin.

	public function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'register_boxes' ) );
		add_action( 'save_post', array( $this, 'save' ), 10, 2 );

		add_action( 'wp_ajax_rmgs_mk_status', array( $this, 'ajax_status' ) );
		add_action( 'wp_ajax_rmgs_mk_generate', array( $this, 'ajax_generate' ) );
		add_action( 'wp_ajax_rmgs_mk_remove', array( $this, 'ajax_remove' ) );
	}

	/* ------------------------------ helpers ------------------------------ */

	public static function created_types() {
		$t = get_option( self::TYPES_OPT, array() );
		return is_array( $t ) ? array_values( $t ) : array();
	}

	/** ACF field named is_rank_math_seo_updated attached to this post type? */
	private function acf_has_field( $post_type ) {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return false;
		}
		$groups = acf_get_field_groups( array( 'post_type' => $post_type ) );
		foreach ( (array) $groups as $g ) {
			$fields = acf_get_fields( $g );
			foreach ( (array) $fields as $f ) {
				if ( isset( $f['name'] ) && RMGS_Plugin::FLAG === $f['name'] ) {
					return true;
				}
			}
		}
		return false;
	}

	private function flagged_count( $post_type ) {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = '1' AND p.post_type = %s AND p.post_status <> 'trash'", // phpcs:ignore
				RMGS_Plugin::FLAG,
				$post_type
			)
		);
	}

	private function rows() {
		$created = self::created_types();
		$rows    = array();
		foreach ( RMGS_Settings::selectable_post_types() as $slug => $obj ) {
			$counts = wp_count_posts( $slug );
			$acf    = $this->acf_has_field( $slug );
			$made   = in_array( $slug, $created, true );
			$rows[] = array(
				'slug'      => $slug,
				'label'     => $obj->labels->name,
				'published' => ( $counts && isset( $counts->publish ) ) ? (int) $counts->publish : 0,
				'flagged'   => $this->flagged_count( $slug ),
				'by_plugin' => $made,
				'by_acf'    => $acf,
				'present'   => ( $made || $acf ),
			);
		}
		return $rows;
	}

	private function posted_types() {
		$req   = isset( $_POST['types'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['types'] ) ) : array(); // phpcs:ignore
		$valid = array_keys( RMGS_Settings::selectable_post_types() );
		return array_values( array_intersect( $req, $valid ) );
	}

	/* ------------------------------ AJAX ------------------------------ */

	public function ajax_status() {
		RMGS_Plugin::guard();
		wp_send_json_success( array( 'rows' => $this->rows() ) );
	}

	public function ajax_generate() {
		RMGS_Plugin::guard();
		$types   = $this->posted_types();
		$created = self::created_types();
		$added   = array();
		$skipped = array();

		$present = array();
		foreach ( $this->rows() as $r ) {
			if ( $r['present'] ) {
				$present[ $r['slug'] ] = true;
			}
		}

		foreach ( $types as $t ) {
			if ( isset( $present[ $t ] ) ) {
				$skipped[] = $t;
				continue;
			}
			$created[] = $t;
			$added[]   = $t;
		}
		update_option( self::TYPES_OPT, array_values( array_unique( $created ) ), false );

		wp_send_json_success(
			array(
				'rows'    => $this->rows(),
				'added'   => $added,
				'skipped' => $skipped,
			)
		);
	}

	public function ajax_remove() {
		RMGS_Plugin::guard();
		$types   = $this->posted_types();
		$created = array_values( array_diff( self::created_types(), $types ) );
		update_option( self::TYPES_OPT, $created, false );
		wp_send_json_success( array( 'rows' => $this->rows() ) );
	}

	/* ------------------------------ meta box ------------------------------ */

	public function register_boxes( $post_type ) {
		if ( in_array( $post_type, self::created_types(), true ) ) {
			add_meta_box(
				'rmgs_flag_box',
				'Rank Math SEO updated (is_rank_math_seo_updated)',
				array( $this, 'render_box' ),
				$post_type,
				'side',
				'default'
			);
		}
	}

	public function render_box( $post ) {
		wp_nonce_field( 'rmgs_flag_save', 'rmgs_flag_nonce' );
		$val = get_post_meta( $post->ID, RMGS_Plugin::FLAG, true );
		?>
		<input type="hidden" name="rmgs_flag_present" value="1">
		<label>
			<input type="checkbox" name="<?php echo esc_attr( RMGS_Plugin::FLAG ); ?>" value="1" <?php checked( '1' === (string) $val ); ?>>
			SEO already updated by AI
		</label>
		<p class="description">Checked posts are skipped by the AI updater. Uncheck to let it process this post again.</p>
		<?php
	}

	public function save( $post_id, $post ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['rmgs_flag_nonce'], $_POST['rmgs_flag_present'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['rmgs_flag_nonce'] ) ), 'rmgs_flag_save' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ! in_array( $post->post_type, self::created_types(), true ) ) {
			return;
		}
		update_post_meta( $post_id, RMGS_Plugin::FLAG, isset( $_POST[ RMGS_Plugin::FLAG ] ) ? 1 : 0 );
	}
}
