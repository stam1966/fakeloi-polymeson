<?php
/**
 * Ενημερώσεις από το GitHub, με τον ενσωματωμένο μηχανισμό «Update URI» του WordPress.
 *
 * Όταν το WordPress ελέγχει για ενημερώσεις, διαβάζεται το update.json του repository. Αν η έκδοση
 * είναι νεότερη, εμφανίζεται στα «Πρόσθετα» και στις «Ενημερώσεις» όπως σε κάθε άλλο πρόσθετο
 * (ένα κλικ ή αυτόματες ενημερώσεις). Η σύνδεση γίνεται μόνο από τον διακομιστή, ποτέ από τους
 * επισκέπτες, και δεν στέλνεται κανένα στοιχείο του σχολείου.
 */

defined( 'ABSPATH' ) || exit;

final class Fakeloi_Polymeson_Updater {

	const SLUG = 'fakeloi-polymeson';
	const REPO = 'https://github.com/stam1966/fakeloi-polymeson';
	const RAW  = 'https://raw.githubusercontent.com/stam1966/fakeloi-polymeson/main/';

	public static function init() {
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 20, 3 );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 10, 2 );
	}

	/** Σύνδεσμος «Έλεγχος για νέα έκδοση» στον κατάλογο των προσθέτων. */
	public static function row_meta( $links, $file ) {
		if ( plugin_basename( FAKELOI_POLYMESON_FILE ) === $file && current_user_can( 'update_plugins' ) ) {
			$links[] = '<a href="' . esc_url( self::check_url() ) . '">Έλεγχος για νέα έκδοση</a>';
		}
		return $links;
	}

	public static function check_url() {
		return self_admin_url( 'update-core.php?force-check=1' );
	}

	/** Η νέα έκδοση που βρήκε το WordPress στον τελευταίο έλεγχο, ή κενό. */
	public static function available() {
		$file    = plugin_basename( FAKELOI_POLYMESON_FILE );
		$updates = get_site_transient( 'update_plugins' );
		$new     = isset( $updates->response[ $file ]->new_version ) ? (string) $updates->response[ $file ]->new_version : '';
		return version_compare( $new, Fakeloi_Polymeson::VERSION, '>' ) ? $new : '';
	}

	/** Μήνυμα με κουμπί ενημέρωσης (σελίδα του προσθέτου). */
	public static function notice_html() {
		$new = current_user_can( 'update_plugins' ) ? self::available() : '';
		if ( '' === $new ) {
			return '';
		}
		$file = plugin_basename( FAKELOI_POLYMESON_FILE );
		$url  = wp_nonce_url( self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $file ) ), 'upgrade-plugin_' . $file );
		return '<div class="notice notice-warning inline fp-update"><p>Υπάρχει νέα έκδοση <strong>' . esc_html( $new ) . '</strong> του προσθέτου. <a href="' . esc_url( $url ) . '">Ενημέρωση τώρα</a></p></div>';
	}

	/** Διαβάζει και ελέγχει το update.json. Επιστρέφει null αν κάτι δεν είναι σωστό. */
	private static function info() {
		$res = wp_remote_get(
			self::RAW . 'update.json',
			array(
				'timeout'    => 8,
				'user-agent' => 'fakeloi-polymeson-updater', // Χωρίς τη διεύθυνση του ιστοτόπου.
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return null;
		}
		$info = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( ! is_array( $info ) ) {
			return null;
		}
		$info = array_map( 'strval', array_filter( $info, 'is_scalar' ) ) + array(
			'version'      => '',
			'download'     => '',
			'requires'     => '',
			'requires_php' => '',
			'tested'       => '',
			'date'         => '',
			'changelog'    => '',
		);
		// Λήψη μόνο από το συγκεκριμένο repository.
		if ( ! preg_match( '/^\d+(\.\d+)+$/', $info['version'] ) || 0 !== strpos( $info['download'], self::RAW ) ) {
			return null;
		}
		return $info;
	}

	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( FAKELOI_POLYMESON_FILE ) !== $plugin_file ) {
			return $update; // Άλλο πρόσθετο που ενημερώνεται επίσης από το GitHub.
		}
		$info = self::info();
		if ( ! $info ) {
			return $update;
		}
		return array(
			'slug'         => self::SLUG,
			'version'      => $info['version'],
			'url'          => self::REPO,
			'package'      => $info['download'],
			'requires'     => $info['requires'],
			'requires_php' => $info['requires_php'],
			'tested'       => $info['tested'],
		);
	}

	/** Το παράθυρο «Προβολή λεπτομερειών». */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$info = self::info();
		if ( ! $info ) {
			return new WP_Error( 'fakeloi_polymeson_info', 'Δεν ήταν δυνατή η σύνδεση με το GitHub. Δοκιμάστε ξανά αργότερα.' );
		}
		return (object) array(
			'name'          => 'Φάκελοι Πολυμέσων',
			'slug'          => self::SLUG,
			'version'       => $info['version'],
			'author'        => 'Σταμάτης Κοκολόγος',
			'homepage'      => self::REPO,
			'requires'      => $info['requires'],
			'requires_php'  => $info['requires_php'],
			'tested'        => $info['tested'],
			'last_updated'  => $info['date'],
			'download_link' => $info['download'],
			'sections'      => array( 'changelog' => self::changelog_html( $info['changelog'] ) ),
		);
	}

	/** «## 1.1.0» → επικεφαλίδα, «- …» → κουκκίδα. */
	private static function changelog_html( $text ) {
		$html = '';
		$list = false;
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( $line );
			$item = 0 === strpos( $line, '- ' );
			if ( $list && ! $item ) {
				$html .= '</ul>';
				$list  = false;
			}
			if ( $item ) {
				$html .= ( $list ? '' : '<ul>' ) . '<li>' . esc_html( substr( $line, 2 ) ) . '</li>';
				$list  = true;
			} elseif ( 0 === strpos( $line, '## ' ) ) {
				$html .= '<h4>' . esc_html( substr( $line, 3 ) ) . '</h4>';
			} elseif ( '' !== $line ) {
				$html .= '<p>' . esc_html( $line ) . '</p>';
			}
		}
		return $html . ( $list ? '</ul>' : '' );
	}
}

Fakeloi_Polymeson_Updater::init();
