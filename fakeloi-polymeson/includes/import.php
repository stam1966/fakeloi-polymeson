<?php
/**
 * Μεταφορά φακέλων από το FileBird. Διαβάζει μόνο τους πίνακές του· δεν τους αλλάζει και δεν τους σβήνει.
 */

defined( 'ABSPATH' ) || exit;

final class Fakeloi_Polymeson_Import {

	const BATCH = 200;
	const META  = '_fp_filebird_id';

	public static function init() {
		add_action( 'wp_ajax_fp_import', array( __CLASS__, 'ajax' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Τα ενεργά πρόσθετα FileBird (Lite, Pro). Το «Document Library» είναι ξεχωριστό και δεν μετράει. */
	public static function filebird_active() {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $active as $file ) {
			$dir = strtolower( dirname( (string) $file ) );
			if ( 0 === strpos( $dir, 'filebird' ) && false === strpos( $dir, 'document-library' ) ) {
				return true;
			}
		}
		return false;
	}

	/** Τα ονόματα των πινάκων, ή null αν λείπουν ή έχουν άλλη μορφή. */
	private static function tables() {
		global $wpdb;
		$folders = $wpdb->prefix . 'fbv';
		$files   = $wpdb->prefix . 'fbv_attachment_folder';
		$need    = array(
			$folders => array( 'id', 'name', 'parent' ),
			$files   => array( 'folder_id', 'attachment_id' ),
		);
		foreach ( $need as $table => $columns ) {
			// phpcs:disable WordPress.DB
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				return null;
			}
			$have = $wpdb->get_col( "SHOW COLUMNS FROM `$table`" );
			// phpcs:enable
			if ( array_diff( $columns, (array) $have ) ) {
				return null;
			}
		}
		return array( $folders, $files );
	}

	/** Πλήθος φακέλων και τοποθετημένων αρχείων στο FileBird (μόνο αρχεία που υπάρχουν ακόμη). */
	private static function found( $tables ) {
		global $wpdb;
		// phpcs:disable WordPress.DB
		return array(
			(int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$tables[0]}`" ),
			(int) $wpdb->get_var( "SELECT COUNT(DISTINCT f.attachment_id) FROM `{$tables[1]}` f INNER JOIN `{$tables[0]}` d ON d.id = f.folder_id INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment'" ),
		);
		// phpcs:enable
	}

	/** Αρχεία που έχουν φάκελο στο FileBird αλλά όχι εδώ. 0 = η μεταφορά είναι πλήρης. */
	private static function missing( $tables ) {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT f.attachment_id) FROM `{$tables[1]}` f
				INNER JOIN `{$tables[0]}` d ON d.id = f.folder_id
				INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment'
				WHERE NOT EXISTS ( SELECT 1 FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = f.attachment_id AND tt.taxonomy = %s )", // phpcs:ignore WordPress.DB
				Fakeloi_Polymeson::TAX
			)
		);
	}

	/** Δημιουργεί τους φακέλους και επιστρέφει: αριθμός FileBird → δικός μας φάκελος. */
	private static function folders( $table ) {
		global $wpdb;
		$rows = array();
		foreach ( (array) $wpdb->get_results( "SELECT id, name, parent FROM `$table` ORDER BY id" ) as $row ) { // phpcs:ignore WordPress.DB
			$rows[ (int) $row->id ] = $row;
		}
		// Όσοι μεταφέρθηκαν σε προηγούμενη εκτέλεση.
		$map  = array();
		$done = get_terms(
			array(
				'taxonomy'   => Fakeloi_Polymeson::TAX,
				'hide_empty' => false,
				'meta_key'   => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery
				'fields'     => 'ids',
			)
		);
		foreach ( is_wp_error( $done ) ? array() : $done as $term_id ) {
			foreach ( get_term_meta( $term_id, self::META ) as $old ) {
				$map[ (int) $old ] = (int) $term_id;
			}
		}
		$make = function ( $id, $path ) use ( &$make, &$map, $rows ) {
			if ( isset( $map[ $id ] ) ) {
				return $map[ $id ];
			}
			// Γονικός που λείπει ή κύκλος: ο φάκελος μπαίνει στο πρώτο επίπεδο.
			$old    = (int) $rows[ $id ]->parent;
			$parent = isset( $rows[ $old ] ) && ! isset( $path[ $old ] ) ? $make( $old, $path + array( $id => 1 ) ) : 0;
			if ( isset( $map[ $id ] ) ) {
				return $map[ $id ];
			}
			$name = sanitize_text_field( Fakeloi_Polymeson::plain( $rows[ $id ]->name ) );
			$name = '' === $name ? 'Φάκελος ' . $id : mb_substr( $name, 0, 190 );
			$term = Fakeloi_Polymeson::find( $name, $parent );
			$term = $term ? $term : Fakeloi_Polymeson::create( $name, $parent );
			if ( is_wp_error( $term ) ) {
				return 0;
			}
			add_term_meta( $term, self::META, $id );
			$map[ $id ] = $term;
			return $term;
		};
		foreach ( array_keys( $rows ) as $id ) {
			$make( $id, array( $id => 1 ) );
		}
		return $map;
	}

	/** Μία παρτίδα αρχείων. Ό,τι έχει ήδη φάκελο εδώ δεν αλλάζει, άρα η μεταφορά επαναλαμβάνεται με ασφάλεια. */
	public static function ajax() {
		check_ajax_referer( Fakeloi_Polymeson::NONCE );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Δεν έχετε δικαίωμα για αυτή την ενέργεια.', 403 );
		}
		$tables = self::tables();
		if ( ! $tables ) {
			wp_send_json_error( 'Δεν βρέθηκαν φάκελοι του FileBird.' );
		}
		global $wpdb;
		$after = absint( $_POST['after'] ?? 0 );
		$map   = self::folders( $tables[0] );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"SELECT f.attachment_id AS id, MIN(f.folder_id) AS folder FROM `{$tables[1]}` f INNER JOIN `{$tables[0]}` d ON d.id = f.folder_id INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' WHERE f.attachment_id > %d GROUP BY f.attachment_id ORDER BY f.attachment_id LIMIT %d", // phpcs:ignore WordPress.DB
				$after,
				self::BATCH
			)
		);
		wp_defer_term_counting( true );
		foreach ( $rows as $row ) {
			$after = (int) $row->id;
			$has   = wp_get_object_terms( $after, Fakeloi_Polymeson::TAX, array( 'fields' => 'ids' ) );
			if ( ! $has && ! empty( $map[ (int) $row->folder ] ) ) {
				Fakeloi_Polymeson::assign( $after, $map[ (int) $row->folder ] );
			}
		}
		wp_defer_term_counting( false );
		$tree = Fakeloi_Polymeson::tree();
		wp_send_json_success(
			array(
				'done'    => count( $rows ),
				'after'   => $after,
				'more'    => self::BATCH === count( $rows ),
				'missing' => self::missing( $tables ),
				'folders' => count( $tree['folders'] ),
				'files'   => $tree['total'] - $tree['none'],
			)
		);
	}

	/** Σελίδες που εμφανίζουν κάτι του FileBird (gallery, βιβλιοθήκη εγγράφων). */
	private static function used_in() {
		global $wpdb;
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
			"SELECT ID, post_title, post_type FROM {$wpdb->posts}
			WHERE post_type NOT IN ('revision','attachment') AND post_status NOT IN ('trash','auto-draft','inherit')
			AND ( post_content LIKE '%wp:filebird%' OR post_content LIKE '%[filebird%' OR post_content LIKE '%[fbdl%' OR post_content LIKE '%[fbv%' )
			ORDER BY post_title LIMIT 100"
		);
	}

	public static function notice() {
		global $pagenow;
		if ( 'upload.php' !== $pagenow || isset( $_GET['page'] ) || ! self::filebird_active() || ! current_user_can( 'manage_options' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		echo '<div class="notice notice-info"><p>Οι «Φάκελοι Πολυμέσων» περιμένουν: όσο είναι ενεργό το FileBird, εμφανίζονται μόνο οι δικοί του φάκελοι. <a href="' . esc_url( admin_url( 'upload.php?page=' . Fakeloi_Polymeson::PAGE ) ) . '">Μεταφορά φακέλων</a></p></div>';
	}

	public static function page() {
		$tables = self::tables();
		$active = self::filebird_active();
		$tree   = Fakeloi_Polymeson::tree();
		$used   = self::used_in();
		?>
		<div class="wrap">
			<h1>Φάκελοι πολυμέσων</h1>
			<?php echo Fakeloi_Polymeson_Updater::notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<p>Τώρα υπάρχουν <strong id="fp-have-folders"><?php echo count( $tree['folders'] ); ?></strong> φάκελοι με <strong id="fp-have-files"><?php echo (int) ( $tree['total'] - $tree['none'] ); ?></strong> αρχεία.
				Η οργάνωση γίνεται στη <a href="<?php echo esc_url( admin_url( 'upload.php' ) ); ?>">Βιβλιοθήκη πολυμέσων</a>.</p>

			<h2>Μεταφορά από το FileBird</h2>
			<?php if ( ! $tables ) : ?>
				<p>Δεν βρέθηκαν φάκελοι του FileBird σε αυτόν τον ιστότοπο.</p>
			<?php else : ?>
				<?php list( $folders, $files ) = self::found( $tables ); ?>
				<p>Στο FileBird βρέθηκαν <strong><?php echo (int) $folders; ?></strong> φάκελοι με <strong><?php echo (int) $files; ?></strong> αρχεία. Η μεταφορά αντιγράφει την οργάνωση· δεν αλλάζει τίποτα στο FileBird ούτε στα αρχεία.</p>
				<p><button type="button" class="button button-primary" id="fp-import">Μεταφορά φακέλων</button> <span id="fp-import-status" role="status"></span></p>
				<h3>Μετά τη μεταφορά</h3>
				<ol>
					<li>Περιμένετε το πράσινο μήνυμα «Όλα τα αρχεία μεταφέρθηκαν».</li>
					<li><?php echo $active ? 'Απενεργοποιήστε το FileBird στα <a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">Πρόσθετα</a>. Τότε εμφανίζονται οι νέοι φάκελοι στη βιβλιοθήκη.' : 'Το FileBird είναι ήδη ανενεργό και οι νέοι φάκελοι εμφανίζονται στη βιβλιοθήκη.'; ?></li>
					<li>Αφού βεβαιωθείτε ότι όλα είναι στη θέση τους, διαγράψτε το.</li>
				</ol>
				<script>
				document.getElementById('fp-import').addEventListener('click', function () {
					var btn = this, out = document.getElementById('fp-import-status'), n = 0;
					btn.disabled = true;
					function fail(m) { out.textContent = 'Η μεταφορά σταμάτησε: ' + m + ' Πατήστε ξανά το κουμπί για να συνεχίσει.'; btn.disabled = false; }
					function result(missing, total) {
						var ok = !missing;
						out.textContent = ok ? '✓ Όλα τα αρχεία μεταφέρθηκαν (' + total + ').' : '⚠ Έμειναν ' + missing + ' αρχεία χωρίς φάκελο. Πατήστε ξανά «Μεταφορά φακέλων» και μην αφαιρέσετε ακόμη το FileBird.';
						out.style.cssText = 'font-weight:600;color:' + (ok ? '#0a5a24' : '#8a1f1f');
					}
					function step(after) {
						out.style.cssText = '';
						out.textContent = 'Μεταφορά… ' + n + ' αρχεία';
						var body = new URLSearchParams({ action: 'fp_import', after: after, _ajax_nonce: <?php echo wp_json_encode( wp_create_nonce( Fakeloi_Polymeson::NONCE ) ); ?> });
						fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); }).then(function (r) {
							if (!r.success) { fail(r.data); return; }
							n += r.data.done;
							document.getElementById('fp-have-folders').textContent = r.data.folders;
							document.getElementById('fp-have-files').textContent = r.data.files;
							if (r.data.more) { step(r.data.after); } else { btn.disabled = false; result(r.data.missing, n); }
						}).catch(function () { fail('πρόβλημα σύνδεσης.'); });
					}
					step(0);
				});
				</script>
			<?php endif; ?>

			<?php if ( $used ) : ?>
				<div class="notice notice-warning inline"><p><strong>Πριν διαγράψετε το FileBird:</strong> οι παρακάτω σελίδες εμφανίζουν στους επισκέπτες στοιχείο του (π.χ. gallery φακέλου) και χωρίς αυτό θα αδειάσουν. Αντικαταστήστε το πρώτα.</p>
				<ul class="ul-disc">
				<?php foreach ( $used as $p ) : ?>
					<li><a href="<?php echo esc_url( (string) get_edit_post_link( $p->ID, 'raw' ) ); ?>"><?php echo esc_html( '' !== $p->post_title ? $p->post_title : '#' . $p->ID ); ?></a> (<?php echo esc_html( $p->post_type ); ?>)</li>
				<?php endforeach; ?>
				</ul></div>
			<?php elseif ( $tables ) : ?>
				<p>Δεν βρέθηκε σελίδα ή άρθρο που να εμφανίζει στους επισκέπτες στοιχείο του FileBird.</p>
			<?php endif; ?>
			<p class="description">Φάκελοι Πολυμέσων <?php echo esc_html( Fakeloi_Polymeson::VERSION ); ?></p>
		</div>
		<?php
	}
}

Fakeloi_Polymeson_Import::init();
