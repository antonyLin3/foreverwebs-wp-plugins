<?php
/**
 * Plugin Name:       FW 活動資訊區塊
 * Description:       活動官網常用的三個區塊：時刻表、資訊卡片、地圖。套用活動主視覺色票，儲存時自動檢查文字與背景的顏色對比（WCAG AA 4.5:1），不足時自動改用可讀的文字色。
 * Version:           1.0.1
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            恆遠數位科技有限公司
 * Author URI:        https://foreverwebs.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fw-event-blocks
 */

defined( 'ABSPATH' ) || exit;

const FW_EVB_OPTION  = 'fw_event_blocks_palette';
const FW_EVB_VERSION = '1.0.1';
const FW_EVB_MIN_CONTRAST = 4.5;

/* ---------- 顏色與對比 ---------- */

/**
 * 把 #rgb 或 #rrggbb 正規化成 #rrggbb，格式不對回空字串。
 */
function fw_evb_hex( $value ): string {
	$value = is_string( $value ) ? strtolower( trim( $value ) ) : '';
	if ( preg_match( '/^#([0-9a-f]{3})$/', $value, $m ) ) {
		$c = $m[1];
		return '#' . $c[0] . $c[0] . $c[1] . $c[1] . $c[2] . $c[2];
	}
	return preg_match( '/^#[0-9a-f]{6}$/', $value ) ? $value : '';
}

/**
 * WCAG 2.x 相對亮度。
 */
function fw_evb_luminance( string $hex ): float {
	$rgb = array_map( 'hexdec', str_split( substr( $hex, 1 ), 2 ) );
	$lin = array_map(
		static function ( $v ) {
			$v = $v / 255;
			return $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
		},
		$rgb
	);
	return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
}

/**
 * 兩個顏色的對比值（1 到 21）。
 */
function fw_evb_contrast( string $a, string $b ): float {
	$la = fw_evb_luminance( $a );
	$lb = fw_evb_luminance( $b );
	return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
}

/**
 * 在指定背景上，黑白兩色挑對比較高的那個。
 */
function fw_evb_readable_on( string $bg ): string {
	return fw_evb_contrast( $bg, '#000000' ) >= fw_evb_contrast( $bg, '#ffffff' ) ? '#000000' : '#ffffff';
}

function fw_evb_defaults(): array {
	return array(
		'primary'    => '#1d3557',
		'on_primary' => '#ffffff',
		'accent'     => '#e63946',
		'surface'    => '#ffffff',
		'text'       => '#1a1a1a',
	);
}

function fw_evb_palette(): array {
	$saved = get_option( FW_EVB_OPTION, array() );
	return wp_parse_args( is_array( $saved ) ? $saved : array(), fw_evb_defaults() );
}

/**
 * 清理色票並修正對比：文字色在對應背景上不足 4.5:1 時改成黑或白，並回傳被修正的項目。
 *
 * @return array{0: array, 1: string[]}
 */
function fw_evb_fix_palette( array $in ): array {
	$out = fw_evb_defaults();
	foreach ( $out as $key => $default ) {
		$hex = fw_evb_hex( $in[ $key ] ?? '' );
		if ( '' !== $hex ) {
			$out[ $key ] = $hex;
		}
	}
	$fixed = array();
	$pairs = array(
		'on_primary' => 'primary',
		'text'       => 'surface',
	);
	foreach ( $pairs as $fg => $bg ) {
		if ( fw_evb_contrast( $out[ $fg ], $out[ $bg ] ) < FW_EVB_MIN_CONTRAST ) {
			$out[ $fg ] = fw_evb_readable_on( $out[ $bg ] );
			$fixed[]    = $fg;
		}
	}
	// 強調色當作連結與標記色使用，放在底色上也要可讀；不夠就調成主色。
	if ( fw_evb_contrast( $out['accent'], $out['surface'] ) < FW_EVB_MIN_CONTRAST ) {
		$out['accent'] = fw_evb_contrast( $out['primary'], $out['surface'] ) >= FW_EVB_MIN_CONTRAST ? $out['primary'] : $out['text'];
		$fixed[]       = 'accent';
	}
	return array( $out, $fixed );
}

/* ---------- 區塊 ---------- */

function fw_evb_register(): void {
	wp_register_script(
		'fw-event-blocks-editor',
		plugins_url( 'editor.js', __FILE__ ),
		array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ),
		FW_EVB_VERSION,
		true
	);
	wp_register_style( 'fw-event-blocks', plugins_url( 'style.css', __FILE__ ), array(), FW_EVB_VERSION );
	wp_add_inline_style( 'fw-event-blocks', fw_evb_css_vars() );

	$common = array(
		'api_version'   => 3,
		'editor_script' => 'fw-event-blocks-editor',
		'style'         => 'fw-event-blocks',
	);
	register_block_type(
		'fw/schedule',
		$common + array(
			'render_callback' => 'fw_evb_render_schedule',
			'attributes'      => array(
				'title' => array( 'type' => 'string', 'default' => '' ),
				'rows'  => array( 'type' => 'string', 'default' => '' ),
			),
		)
	);
	register_block_type(
		'fw/info-card',
		$common + array(
			'render_callback' => 'fw_evb_render_card',
			'attributes'      => array(
				'heading'  => array( 'type' => 'string', 'default' => '' ),
				'body'     => array( 'type' => 'string', 'default' => '' ),
				'linkUrl'  => array( 'type' => 'string', 'default' => '' ),
				'linkText' => array( 'type' => 'string', 'default' => '' ),
			),
		)
	);
	register_block_type(
		'fw/map',
		$common + array(
			'render_callback' => 'fw_evb_render_map',
			'attributes'      => array(
				'title'   => array( 'type' => 'string', 'default' => '' ),
				'address' => array( 'type' => 'string', 'default' => '' ),
			),
		)
	);
}
add_action( 'init', 'fw_evb_register' );

function fw_evb_css_vars(): string {
	$p = fw_evb_palette();
	return sprintf(
		':root{--fw-evb-primary:%s;--fw-evb-on-primary:%s;--fw-evb-accent:%s;--fw-evb-surface:%s;--fw-evb-text:%s}',
		$p['primary'],
		$p['on_primary'],
		$p['accent'],
		$p['surface'],
		$p['text']
	);
}

/**
 * 時刻表每行格式：「時間|節目|地點」，地點可省略。空行與只有分隔符號的行略過。
 *
 * @return array<int, array{time: string, title: string, place: string}>
 */
function fw_evb_parse_rows( string $rows ): array {
	$out = array();
	foreach ( preg_split( '/\r\n|\r|\n/', $rows ) as $line ) {
		$parts = array_map( 'trim', explode( '|', $line ) );
		if ( '' === ( $parts[0] ?? '' ) && '' === ( $parts[1] ?? '' ) ) {
			continue;
		}
		$out[] = array(
			'time'  => $parts[0] ?? '',
			'title' => $parts[1] ?? '',
			'place' => $parts[2] ?? '',
		);
	}
	return $out;
}

function fw_evb_render_schedule( array $attr ): string {
	$rows = fw_evb_parse_rows( (string) ( $attr['rows'] ?? '' ) );
	if ( ! $rows ) {
		return '';
	}
	$title    = (string) ( $attr['title'] ?? '' );
	$has_place = (bool) array_filter( array_column( $rows, 'place' ) );
	$html     = '<div class="fw-evb fw-evb-schedule">';
	$html    .= '<table class="fw-evb-schedule__table">';
	if ( '' !== $title ) {
		$html .= '<caption>' . esc_html( $title ) . '</caption>';
	}
	$html .= '<thead><tr><th scope="col">' . esc_html__( '時間', 'fw-event-blocks' ) . '</th><th scope="col">' . esc_html__( '節目', 'fw-event-blocks' ) . '</th>';
	if ( $has_place ) {
		$html .= '<th scope="col">' . esc_html__( '地點', 'fw-event-blocks' ) . '</th>';
	}
	$html .= '</tr></thead><tbody>';
	foreach ( $rows as $r ) {
		$html .= '<tr><td>' . esc_html( $r['time'] ) . '</td><td>' . esc_html( $r['title'] ) . '</td>';
		if ( $has_place ) {
			$html .= '<td>' . esc_html( $r['place'] ) . '</td>';
		}
		$html .= '</tr>';
	}
	return $html . '</tbody></table></div>';
}

function fw_evb_render_card( array $attr ): string {
	$heading = (string) ( $attr['heading'] ?? '' );
	$body    = (string) ( $attr['body'] ?? '' );
	if ( '' === $heading && '' === $body ) {
		return '';
	}
	$url  = esc_url( (string) ( $attr['linkUrl'] ?? '' ) );
	$text = (string) ( $attr['linkText'] ?? '' );
	$html = '<section class="fw-evb fw-evb-card">';
	if ( '' !== $heading ) {
		$html .= '<h3 class="fw-evb-card__heading">' . esc_html( $heading ) . '</h3>';
	}
	if ( '' !== $body ) {
		$html .= '<div class="fw-evb-card__body">' . wpautop( esc_html( $body ) ) . '</div>';
	}
	if ( $url ) {
		$html .= '<p class="fw-evb-card__more"><a href="' . $url . '">' . esc_html( '' !== $text ? $text : __( '了解更多', 'fw-event-blocks' ) ) . '</a></p>';
	}
	return $html . '</section>';
}

function fw_evb_render_map( array $attr ): string {
	$address = trim( (string) ( $attr['address'] ?? '' ) );
	if ( '' === $address ) {
		return '';
	}
	$title = (string) ( $attr['title'] ?? '' );
	$label = '' !== $title ? $title : $address;
	$embed = 'https://www.google.com/maps?output=embed&q=' . rawurlencode( $address );
	$open  = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $address );
	return '<figure class="fw-evb fw-evb-map">'
		. '<iframe src="' . esc_url( $embed ) . '" title="' . esc_attr( sprintf( /* translators: %s 地點名稱 */ __( '%s 地圖', 'fw-event-blocks' ), $label ) ) . '" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>'
		. '<figcaption>' . esc_html( $label ) . '（' . esc_html( $address ) . '） <a href="' . esc_url( $open ) . '">' . esc_html__( '在 Google 地圖開啟', 'fw-event-blocks' ) . '</a></figcaption>'
		. '</figure>';
}

/* ---------- 色票設定頁 ---------- */

add_action(
	'admin_menu',
	static function () {
		add_options_page(
			__( '活動色票', 'fw-event-blocks' ),
			__( '活動色票', 'fw-event-blocks' ),
			'manage_options',
			'fw-event-blocks',
			'fw_evb_page'
		);
	}
);

function fw_evb_handle_post(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '權限不足。', 'fw-event-blocks' ), 403 );
	}
	check_admin_referer( 'fw_evb_save' );
	$raw = array_map( 'sanitize_text_field', wp_unslash( (array) ( $_POST['fw_evb'] ?? array() ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	list( $palette, $fixed ) = fw_evb_fix_palette( $raw );
	update_option( FW_EVB_OPTION, $palette, true );
	wp_safe_redirect( add_query_arg( array( 'updated' => '1', 'fixed' => implode( ',', $fixed ) ), admin_url( 'options-general.php?page=fw-event-blocks' ) ) );
	exit;
}
add_action( 'admin_post_fw_evb_save', 'fw_evb_handle_post' );

function fw_evb_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$p      = fw_evb_palette();
	$labels = array(
		'primary'    => __( '主色（區塊標題底色）', 'fw-event-blocks' ),
		'on_primary' => __( '主色上的文字色', 'fw-event-blocks' ),
		'accent'     => __( '強調色（連結、標記）', 'fw-event-blocks' ),
		'surface'    => __( '內容底色', 'fw-event-blocks' ),
		'text'       => __( '內容文字色', 'fw-event-blocks' ),
	);
	$fixed = array_filter( explode( ',', sanitize_text_field( wp_unslash( $_GET['fixed'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
	?>
	<div class="wrap">
		<h1><?php esc_html_e( '活動色票', 'fw-event-blocks' ); ?></h1>
		<p><?php esc_html_e( '輸入活動主視覺的顏色。儲存時會檢查文字與背景的對比是否達 4.5:1（無障礙 AA），不足的項目會自動改成可讀的顏色。', 'fw-event-blocks' ); ?></p>
		<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success"><p><?php esc_html_e( '已儲存。', 'fw-event-blocks' ); ?></p></div>
		<?php endif; ?>
		<?php if ( $fixed ) : ?>
			<div class="notice notice-warning"><p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s 被調整的項目 */
						__( '以下顏色對比不足，已自動調整：%s', 'fw-event-blocks' ),
						implode( '、', array_map( static fn( $k ) => $labels[ $k ] ?? $k, $fixed ) )
					)
				);
				?>
			</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="fw_evb_save">
			<?php wp_nonce_field( 'fw_evb_save' ); ?>
			<table class="form-table" role="presentation">
				<?php foreach ( $labels as $key => $label ) : ?>
					<tr>
						<th scope="row"><label for="fw-evb-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
						<td><input id="fw-evb-<?php echo esc_attr( $key ); ?>" type="color" name="fw_evb[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $p[ $key ] ); ?>"></td>
					</tr>
				<?php endforeach; ?>
			</table>
			<p><?php
				echo esc_html(
					sprintf(
						/* translators: 1: 主色對比 2: 內容對比 */
						__( '目前對比：主色上的文字 %1$s:1，內容文字 %2$s:1', 'fw-event-blocks' ),
						number_format( fw_evb_contrast( $p['on_primary'], $p['primary'] ), 2 ),
						number_format( fw_evb_contrast( $p['text'], $p['surface'] ), 2 )
					)
				);
			?></p>
			<?php submit_button( __( '儲存', 'fw-event-blocks' ) ); ?>
		</form>
	</div>
	<?php
}
