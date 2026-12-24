<?php
/**
 * Plugin Name:       Φάκελοι Πολυμέσων
 * Plugin URI:        https://github.com/stam1966/fakeloi-polymeson
 * Update URI:        https://github.com/stam1966/fakeloi-polymeson
 * Description:       Φάκελοι και υποφάκελοι στη βιβλιοθήκη πολυμέσων, με μεταφορά και απόθεση. Οι διευθύνσεις των αρχείων δεν αλλάζουν. Μεταφέρει τους φακέλους από το FileBird.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Σταμάτης Κοκολόγος
 * License:           GPL-2.0-or-later
 * Text Domain:       fakeloi-polymeson
 */

defined( 'ABSPATH' ) || exit;

define( 'FAKELOI_POLYMESON_FILE', __FILE__ );
require_once __DIR__ . '/includes/updater.php';
require_once __DIR__ . '/includes/import.php';

final class Fakeloi_Polymeson {

	const VERSION = '1.2.0';
	const TAX     = 'fakelos_polymeson';
	const PAGE    = 'fakeloi-polymeson';
	const NONCE   = 'fakeloi_polymeson';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_links' ) );

		foreach ( array( 'tree', 'save', 'delete', 'move' ) as $action ) {
			add_action( 'wp_ajax_fp_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}

		// Όσο είναι ενεργό το FileBird, δεν εμφανίζονται δύο δέντρα φακέλων μαζί.
		if ( Fakeloi_Polymeson_Import::filebird_active() ) {
			return;
		}
		add_action( 'wp_enqueue_media', array( __CLASS__, 'assets' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'list_assets' ) );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'filter_grid' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_list' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'keep_folder' ) );
		add_filter( 'manage_media_columns', array( __CLASS__, 'column' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column_value' ), 10, 2 );
		add_action( 'add_attachment', array( __CLASS__, 'on_upload' ) );
		add_action( 'pre-upload-ui', array( __CLASS__, 'upload_select' ) );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'field' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'save_field' ), 10, 2 );
	}

	/* ---------- Δεδομένα ---------- */

	public static function register() {
		register_taxonomy(
			self::TAX,
			'attachment',
			array(
				'labels'                => array( 'name' => 'Φάκελοι πολυμέσων' ),
				'public'                => false,
				'show_ui'               => false,
				'show_in_rest'          => false,
				'query_var'             => false,
				'rewrite'               => false,
				'hierarchical'          => true,
				'update_count_callback' => '_update_generic_term_count',
			)
		);
	}

	/** Δημιουργία, μετονομασία και διαγραφή φακέλων: συντάκτες (editor) και διαχειριστές. */
	private static function can_manage() {
		return current_user_can( 'upload_files' ) && current_user_can( 'edit_others_posts' );
	}

	public static function plain( $name ) {
		return html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
	}

	/** Όλοι οι φάκελοι με το πλήθος των αρχείων τους. */
	public static function tree() {
		global $wpdb;
		$counts = array();
		$rows   = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT tt.term_id AS id, COUNT(p.ID) AS n
				FROM {$wpdb->term_taxonomy} tt
				INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tt.taxonomy = %s AND p.post_type = 'attachment' AND p.post_status IN ('inherit','private')
				GROUP BY tt.term_id",
				self::TAX
			)
		);
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row->id ] = (int) $row->n;
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status IN ('inherit','private')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$folders = array();
		foreach ( self::terms() as $term ) {
			$folders[] = array(
				'id'     => (int) $term->term_id,
				'name'   => self::plain( $term->name ),
				'parent' => (int) $term->parent,
				'count'  => $counts[ $term->term_id ] ?? 0,
			);
		}
		return array(
			'folders' => $folders,
			'total'   => $total,
			'none'    => max( 0, $total - array_sum( $counts ) ),
		);
	}

	private static function terms() {
		$terms = get_terms(
			array(
				'taxonomy'   => self::TAX,
				'hide_empty' => false,
			)
		);
		return is_wp_error( $terms ) ? array() : $terms;
	}

	public static function exists( $id ) {
		return $id > 0 && get_term( $id, self::TAX ) instanceof WP_Term;
	}

	/** Φάκελος με το ίδιο όνομα στο ίδιο επίπεδο (πεζά/κεφαλαία δεν παίζουν ρόλο), ή 0. */
	public static function find( $name, $parent, $except = 0 ) {
		$want = mb_strtolower( $name );
		foreach ( self::terms() as $term ) {
			if ( (int) $term->parent === (int) $parent && (int) $term->term_id !== (int) $except && mb_strtolower( self::plain( $term->name ) ) === $want ) {
				return (int) $term->term_id;
			}
		}
		return 0;
	}

	public static function create( $name, $parent ) {
		$res = wp_insert_term(
			wp_slash( $name ),
			self::TAX,
			array(
				'parent' => (int) $parent,
				'slug'   => 'fp-' . strtolower( wp_generate_password( 12, false ) ),
			)
		);
		return is_wp_error( $res ) ? $res : (int) $res['term_id'];
	}

	/** Κάθε αρχείο ανήκει σε έναν φάκελο· 0 = χωρίς φάκελο. */
	public static function assign( $attachment, $folder ) {
		wp_set_object_terms( (int) $attachment, $folder > 0 ? array( (int) $folder ) : array(), self::TAX );
	}

	private static function folder_of( $attachment ) {
		$ids = wp_get_object_terms( $attachment, self::TAX, array( 'fields' => 'ids' ) );
		return is_wp_error( $ids ) || ! $ids ? 0 : (int) $ids[0];
	}

	/* ---------- Ενέργειες (AJAX) ---------- */

	private static function check( $manage ) {
		check_ajax_referer( self::NONCE );
		if ( ! ( $manage ? self::can_manage() : current_user_can( 'upload_files' ) ) ) {
			wp_send_json_error( 'Δεν έχετε δικαίωμα για αυτή την ενέργεια.', 403 );
		}
	}

	public static function ajax_tree() {
		self::check( false );
		wp_send_json_success( self::tree() );
	}

	/** Νέος φάκελος, μετονομασία ή/και αλλαγή θέσης. */
	public static function ajax_save() {
		self::check( true );
		$id     = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$parent = absint( $_POST['parent'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$name   = is_string( $_POST['name'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		if ( '' === $name || mb_strlen( $name ) > 190 ) {
			wp_send_json_error( 'Γράψτε ένα όνομα για τον φάκελο (έως 190 χαρακτήρες).' );
		}
		if ( ( $id && ! self::exists( $id ) ) || ( $parent && ! self::exists( $parent ) ) ) {
			wp_send_json_error( 'Ο φάκελος δεν υπάρχει πια. Ανανεώστε τη σελίδα.' );
		}
		if ( $id && $parent && ( $id === $parent || in_array( $id, get_ancestors( $parent, self::TAX, 'taxonomy' ), true ) ) ) {
			wp_send_json_error( 'Ένας φάκελος δεν μπορεί να μπει μέσα στον εαυτό του.' );
		}
		if ( self::find( $name, $parent, $id ) ) {
			wp_send_json_error( 'Υπάρχει ήδη φάκελος με αυτό το όνομα στο ίδιο σημείο.' );
		}
		if ( $id ) {
			$res = wp_update_term(
				$id,
				self::TAX,
				array(
					'name'   => wp_slash( $name ),
					'parent' => $parent,
				)
			);
		} else {
			$res = self::create( $name, $parent );
			$id  = is_wp_error( $res ) ? 0 : $res;
		}
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( $res->get_error_message() );
		}
		wp_send_json_success( self::tree() + array( 'id' => $id ) );
	}

	/** Διαγραφή φακέλου: τα αρχεία μένουν (χωρίς φάκελο) και οι υποφάκελοι ανεβαίνουν ένα επίπεδο. */
	public static function ajax_delete() {
		self::check( true );
		$id = absint( $_POST['id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( self::exists( $id ) ) {
			$res = wp_delete_term( $id, self::TAX );
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( $res->get_error_message() );
			}
		}
		wp_send_json_success( self::tree() );
	}

	/** Μετακίνηση αρχείων σε φάκελο. */
	public static function ajax_move() {
		self::check( false );
		$folder = absint( $_POST['folder'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		$ids    = array_filter( array_map( 'absint', explode( ',', is_string( $_POST['ids'] ?? null ) ? wp_unslash( $_POST['ids'] ) : '' ) ) ); // phpcs:ignore
		if ( $folder && ! self::exists( $folder ) ) {
			wp_send_json_error( 'Ο φάκελος δεν υπάρχει πια. Ανανεώστε τη σελίδα.' );
		}
		$moved = 0;
		$from  = array(); // προηγούμενος φάκελος → αρχεία, για την «Αναίρεση»
		foreach ( array_unique( $ids ) as $id ) {
			if ( 'attachment' === get_post_type( $id ) && current_user_can( 'edit_post', $id ) ) {
				$from[ self::folder_of( $id ) ][] = $id;
				self::assign( $id, $folder );
				++$moved;
			}
		}
		if ( ! $moved ) {
			wp_send_json_error( 'Δεν μετακινήθηκε κανένα αρχείο. Ίσως ανήκουν σε άλλον χρήστη.' );
		}
		wp_send_json_success(
			self::tree() + array(
				'moved' => $moved,
				'from'  => (object) $from,
			)
		);
	}

	/* ---------- Φιλτράρισμα ---------- */

	/** $folder: αριθμός φακέλου ή -1 για τα αρχεία χωρίς φάκελο. */
	private static function tax_query( $folder, $children ) {
		if ( -1 === $folder ) {
			return array(
				'taxonomy' => self::TAX,
				'operator' => 'NOT EXISTS',
			);
		}
		return array(
			'taxonomy'         => self::TAX,
			'terms'            => array( $folder ),
			'include_children' => (bool) $children,
		);
	}

	public static function filter_grid( $query ) {
		$folder = (int) ( $_REQUEST['query']['fp_folder'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $folder ) {
			$query['tax_query']   = (array) ( $query['tax_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery
			$query['tax_query'][] = self::tax_query( $folder, ! empty( $_REQUEST['query']['fp_sub'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		return $query;
	}

	private static function list_folder() {
		$v = $_GET['fp_folder'] ?? 0; // phpcs:ignore
		return is_scalar( $v ) ? (int) $v : 0;
	}

	public static function filter_list( $query ) {
		global $pagenow;
		$folder = self::list_folder();
		if ( ! $folder || ! is_admin() || 'upload.php' !== $pagenow || ! $query->is_main_query() ) {
			return;
		}
		$tax   = (array) $query->get( 'tax_query' );
		$tax   = array_filter( $tax );
		$tax[] = self::tax_query( $folder, ! empty( $_GET['fp_sub'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$query->set( 'tax_query', $tax );
	}

	/** Αναζήτηση και φίλτρα της λίστας μένουν μέσα στον ίδιο φάκελο. */
	public static function keep_folder( $post_type ) {
		if ( 'attachment' === $post_type && self::list_folder() ) {
			echo '<input type="hidden" name="fp_folder" value="' . (int) self::list_folder() . '">';
			if ( ! empty( $_GET['fp_sub'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
				echo '<input type="hidden" name="fp_sub" value="1">';
			}
		}
	}

	/** Στήλη «Φάκελος» στην προβολή λίστας, μετά το όνομα του αρχείου. */
	public static function column( $columns ) {
		$out = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['fp_folder'] = 'Φάκελος';
			}
		}
		return $out;
	}

	public static function column_value( $column, $id ) {
		if ( 'fp_folder' !== $column ) {
			return;
		}
		$terms = get_the_terms( $id, self::TAX );
		if ( ! $terms || is_wp_error( $terms ) ) {
			echo '<span aria-hidden="true">—</span><span class="screen-reader-text">Χωρίς φάκελο</span>';
			return;
		}
		$url = add_query_arg(
			array(
				'mode'      => 'list',
				'fp_folder' => $terms[0]->term_id,
			),
			admin_url( 'upload.php' )
		);
		echo '<a href="' . esc_url( $url ) . '">' . esc_html( self::plain( $terms[0]->name ) ) . '</a>';
	}

	/* ---------- Μεταφόρτωση και στοιχεία αρχείου ---------- */

	public static function on_upload( $id ) {
		$folder = absint( is_scalar( $_POST['fp_folder'] ?? null ) ? $_POST['fp_folder'] : 0 ); // phpcs:ignore WordPress.Security.NonceVerification -- το αίτημα μεταφόρτωσης έχει ήδη ελεγχθεί
		if ( $folder && current_user_can( 'upload_files' ) && self::exists( $folder ) ) {
			self::assign( $id, $folder );
		}
	}

	/** Λίστα επιλογών με εσοχές. */
	public static function options( $selected ) {
		return wp_dropdown_categories(
			array(
				'taxonomy'          => self::TAX,
				'hide_empty'        => 0,
				'hierarchical'      => 1,
				'orderby'           => 'name',
				'name'              => 'fp_options',
				'show_option_none'  => '— Χωρίς φάκελο —',
				'option_none_value' => 0,
				'selected'          => $selected,
				'echo'              => 0,
			)
		);
	}

	public static function upload_select() {
		global $pagenow;
		if ( 'media-new.php' !== $pagenow ) {
			return;
		}
		$select = preg_replace( '/<select[^>]*>/', '<select name="fp_folder" id="fp-upload-folder">', self::options( self::list_folder() ), 1 );
		echo '<p><label for="fp-upload-folder"><strong>Αποθήκευση στον φάκελο:</strong></label> ' . $select . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		?>
		<script>
		(function () {
			var s = document.getElementById('fp-upload-folder');
			function set() {
				[window.wpUploaderInit, window.uploader && window.uploader.settings].forEach(function (o) {
					if (o && o.multipart_params) { o.multipart_params.fp_folder = s.value; }
				});
			}
			s.addEventListener('change', set);
			document.addEventListener('DOMContentLoaded', set);
			window.addEventListener('load', set);
		}());
		</script>
		<?php
	}

	public static function field( $fields, $post ) {
		if ( 'attachment' !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $fields;
		}
		$name   = 'attachments[' . (int) $post->ID . '][fp_folder]';
		$select = preg_replace( '/<select[^>]*>/', '<select name="' . esc_attr( $name ) . '" id="attachments-' . (int) $post->ID . '-fp_folder" style="max-width:100%">', self::options( self::folder_of( $post->ID ) ), 1 );

		$fields['fp_folder'] = array(
			'label' => 'Φάκελος',
			'input' => 'html',
			'html'  => $select,
		);
		return $fields;
	}

	public static function save_field( $post, $data ) {
		if ( isset( $data['fp_folder'] ) && current_user_can( 'edit_post', $post['ID'] ) ) {
			$folder = absint( $data['fp_folder'] );
			if ( 0 === $folder || self::exists( $folder ) ) {
				self::assign( $post['ID'], $folder );
			}
		}
		return $post;
	}

	/* ---------- Αρχεία JS/CSS ---------- */

	public static function assets() {
		if ( ! current_user_can( 'upload_files' ) ) {
			return;
		}
		self::enqueue( array( 'jquery', 'media-views', 'wp-api-fetch' ), 0 );
	}

	public static function list_assets( $hook ) {
		if ( 'upload.php' === $hook && 'list' === get_user_option( 'media_library_mode' ) && current_user_can( 'upload_files' ) ) {
			self::enqueue( array( 'jquery' ), 1 );
		}
	}

	private static function enqueue( $deps, $list ) {
		wp_enqueue_style( 'fakeloi-polymeson', plugins_url( 'assets/folders.css', __FILE__ ), array( 'dashicons' ), self::VERSION );
		wp_enqueue_script( 'fakeloi-polymeson', plugins_url( 'assets/folders.js', __FILE__ ), $deps, self::VERSION, true );
		if ( wp_scripts()->get_data( 'fakeloi-polymeson', 'before' ) ) {
			return;
		}
		$data = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'upload'  => admin_url( 'media-new.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'manage'  => self::can_manage(),
			'list'    => (bool) $list,
			'current' => $list ? self::list_folder() : 0,
			'sub'     => $list && ! empty( $_GET['fp_sub'] ), // phpcs:ignore WordPress.Security.NonceVerification
			'tree'    => self::tree(),
		);
		wp_add_inline_script( 'fakeloi-polymeson', 'window.fakeloiPolymeson=' . wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}

	/* ---------- Σελίδα προσθέτου ---------- */

	public static function menu() {
		add_media_page( 'Φάκελοι πολυμέσων', 'Φάκελοι', 'manage_options', self::PAGE, array( 'Fakeloi_Polymeson_Import', 'page' ) );
	}

	/** Πλαίσιο στην αρχική του πίνακα ελέγχου, όπως στα άλλα πρόσθετα του σχολείου. */
	public static function dashboard() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'fakeloi_polymeson', 'Φάκελοι πολυμέσων', array( __CLASS__, 'dashboard_box' ) );
		}
	}

	public static function dashboard_box() {
		echo Fakeloi_Polymeson_Updater::notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput
		$tree = self::tree();
		$n    = count( $tree['folders'] );
		echo '<p><strong>' . esc_html( ( 1 === $n ? '1 φάκελος' : $n . ' φάκελοι' ) . ' · ' . ( 1 === $tree['total'] ? '1 αρχείο' : $tree['total'] . ' αρχεία' ) ) . '</strong></p>';
		if ( Fakeloi_Polymeson_Import::filebird_active() ) {
			echo '<p>Το FileBird είναι ακόμη ενεργό. Οι φάκελοι εμφανίζονται στη βιβλιοθήκη αφού το απενεργοποιήσετε.</p>';
		} elseif ( $n && $tree['none'] ) {
			echo '<p>' . esc_html( 1 === $tree['none'] ? '1 αρχείο δεν είναι σε φάκελο.' : $tree['none'] . ' αρχεία δεν είναι σε φάκελο.' ) . '</p>';
		}
		echo '<p><a class="button" href="' . esc_url( admin_url( 'upload.php' ) ) . '">Άνοιγμα βιβλιοθήκης</a></p>';
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'upload.php?page=' . self::PAGE ) ) . '">Μεταφορά από FileBird</a>' );
		return $links;
	}
}

Fakeloi_Polymeson::init();
