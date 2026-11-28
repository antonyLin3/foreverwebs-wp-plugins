<?php
/**
 * Plugin Name:       FW 緊急公告橫幅
 * Description:       後台一鍵發布全站置頂緊急公告（颱風、活動異動等），可設定開始與結束時間；多站台網路下可由網路管理者發布，所有子網站同步顯示。
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            恆遠數位科技有限公司
 * Author URI:        https://foreverwebs.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fw-emergency-banner
 */

defined( 'ABSPATH' ) || exit;

const FW_EB_OPTION = 'fw_emergency_banner';
const FW_EB_LEVELS = array( 'info', 'warning', 'danger' );

/**
 * 公告設定存在哪裡：多站台網路用網路層級設定（所有子網站共用），單一網站用一般設定。
 */
function fw_eb_get(): array {
	$defaults = array(
		'enabled' => false,
		'message' => '',
		'level'   => 'warning',
		'link'    => '',
		'start'   => '',
		'end'     => '',
	);
	$saved = is_multisite() ? get_site_option( FW_EB_OPTION, array() ) : get_option( FW_EB_OPTION, array() );
	return wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
}

function fw_eb_save( array $data ): void {
	if ( is_multisite() ) {
		update_site_option( FW_EB_OPTION, $data );
	} else {
		update_option( FW_EB_OPTION, $data, true );
	}
}

/**
 * 把後台輸入整理成可存的資料。時間以網站時區的「YYYY-MM-DDTHH:MM」輸入，存成 UTC 時間戳記。
 */
function fw_eb_sanitize( array $in ): array {
	$level = isset( $in['level'] ) ? sanitize_key( $in['level'] ) : 'warning';
	return array(
		'enabled' => ! empty( $in['enabled'] ),
		'message' => isset( $in['message'] ) ? sanitize_textarea_field( wp_unslash( $in['message'] ) ) : '',
		'level'   => in_array( $level, FW_EB_LEVELS, true ) ? $level : 'warning',
		'link'    => isset( $in['link'] ) ? esc_url_raw( wp_unslash( $in['link'] ) ) : '',
		'start'   => fw_eb_local_to_ts( $in['start'] ?? '' ),
		'end'     => fw_eb_local_to_ts( $in['end'] ?? '' ),
	);
}

function fw_eb_local_to_ts( $value ): string {
	$value = is_string( $value ) ? trim( wp_unslash( $value ) ) : '';
	if ( '' === $value ) {
		return '';
	}
	$dt = date_create_immutable( $value, wp_timezone() );
	return $dt ? (string) $dt->getTimestamp() : '';
}

function fw_eb_ts_to_local( $ts ): string {
	if ( '' === $ts || null === $ts ) {
		return '';
	}
	return wp_date( 'Y-m-d\TH:i', (int) $ts );
}

/**
 * 現在是否該顯示：要啟用、有內容，而且在設定的時間區間內（沒設就不限）。
 */
function fw_eb_is_active( array $b, ?int $now = null ): bool {
	$now = $now ?? time();
	if ( empty( $b['enabled'] ) || '' === trim( (string) $b['message'] ) ) {
		return false;
	}
	if ( '' !== $b['start'] && $now < (int) $b['start'] ) {
		return false;
	}
	if ( '' !== $b['end'] && $now >= (int) $b['end'] ) {
		return false;
	}
	return true;
}

/* ---------- 前台顯示 ---------- */

function fw_eb_render(): void {
	static $done = false;
	$b = fw_eb_get();
	if ( $done || is_admin() || ! fw_eb_is_active( $b ) ) {
		return;
	}
	$done  = true;
	$label = array(
		'info'    => __( '公告', 'fw-emergency-banner' ),
		'warning' => __( '重要公告', 'fw-emergency-banner' ),
		'danger'  => __( '緊急公告', 'fw-emergency-banner' ),
	)[ $b['level'] ];
	printf(
		'<div class="fw-eb fw-eb--%1$s" role="region" aria-label="%2$s"><p class="fw-eb__text"><strong class="fw-eb__label">%2$s</strong> %3$s%4$s</p></div>',
		esc_attr( $b['level'] ),
		esc_html( $label ),
		nl2br( esc_html( $b['message'] ) ),
		$b['link'] ? ' <a class="fw-eb__link" href="' . esc_url( $b['link'] ) . '">' . esc_html__( '詳細說明', 'fw-emergency-banner' ) . '</a>' : ''
	);
}
add_action( 'wp_body_open', 'fw_eb_render', 1 );
// 佈景主題沒有呼叫 wp_body_open 時的備援：改在頁尾輸出（同一頁只會輸出一次）。
add_action( 'wp_footer', 'fw_eb_render', 1 );

function fw_eb_styles(): void {
	if ( ! fw_eb_is_active( fw_eb_get() ) ) {
		return;
	}
	// 顏色組合的對比都在 7:1 以上（WCAG AAA），不受佈景主題影響。
	$css = '.fw-eb{position:relative;z-index:99999;margin:0;padding:.75rem 1rem;font-size:1rem;line-height:1.6;text-align:center}'
		. '.fw-eb__text{margin:0}.fw-eb__label{margin-right:.5em}'
		. '.fw-eb a.fw-eb__link{color:inherit;text-decoration:underline;font-weight:700}'
		. '.fw-eb a.fw-eb__link:focus-visible{outline:3px solid currentColor;outline-offset:2px}'
		. '.fw-eb--info{background:#e8f1fb;color:#0b2e59}'
		. '.fw-eb--warning{background:#fff4d6;color:#3d2b00}'
		. '.fw-eb--danger{background:#8b0000;color:#ffffff}';
	wp_register_style( 'fw-emergency-banner', false, array(), '1.0.0' );
	wp_enqueue_style( 'fw-emergency-banner' );
	wp_add_inline_style( 'fw-emergency-banner', $css );
}
add_action( 'wp_enqueue_scripts', 'fw_eb_styles' );

/* ---------- 後台設定頁 ---------- */

function fw_eb_capability(): string {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

function fw_eb_menu(): void {
	$hook = is_multisite() ? 'network_admin_menu' : 'admin_menu';
	add_action(
		$hook,
		static function () {
			add_menu_page(
				__( '緊急公告', 'fw-emergency-banner' ),
				__( '緊急公告', 'fw-emergency-banner' ),
				fw_eb_capability(),
				'fw-emergency-banner',
				'fw_eb_page',
				'dashicons-megaphone',
				3
			);
		}
	);
}
fw_eb_menu();

function fw_eb_handle_post(): void {
	if ( ! current_user_can( fw_eb_capability() ) ) {
		wp_die( esc_html__( '權限不足。', 'fw-emergency-banner' ), 403 );
	}
	check_admin_referer( 'fw_eb_save' );
	$data = fw_eb_sanitize( (array) ( $_POST['fw_eb'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 在 fw_eb_sanitize 逐欄清理。
	if ( isset( $_POST['fw_eb_action'] ) && 'off' === $_POST['fw_eb_action'] ) {
		$data            = fw_eb_get();
		$data['enabled'] = false;
	}
	fw_eb_save( $data );
	/**
	 * 公告更新後觸發，可用來清除頁面快取。
	 */
	do_action( 'fw_emergency_banner_updated', $data );
	$url = is_multisite() ? network_admin_url( 'admin.php?page=fw-emergency-banner' ) : admin_url( 'admin.php?page=fw-emergency-banner' );
	wp_safe_redirect( add_query_arg( 'updated', '1', $url ) );
	exit;
}
add_action( 'admin_post_fw_eb_save', 'fw_eb_handle_post' );

function fw_eb_page(): void {
	if ( ! current_user_can( fw_eb_capability() ) ) {
		return;
	}
	$b      = fw_eb_get();
	$active = fw_eb_is_active( $b );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( '緊急公告', 'fw-emergency-banner' ); ?></h1>
		<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success"><p><?php esc_html_e( '已儲存。', 'fw-emergency-banner' ); ?></p></div>
		<?php endif; ?>
		<p>
			<?php esc_html_e( '目前狀態：', 'fw-emergency-banner' ); ?>
			<strong><?php echo $active ? esc_html__( '顯示中', 'fw-emergency-banner' ) : esc_html__( '未顯示', 'fw-emergency-banner' ); ?></strong>
			<?php if ( is_multisite() ) : ?>
				<?php esc_html_e( '（多站台網路：所有子網站同步顯示）', 'fw-emergency-banner' ); ?>
			<?php endif; ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="fw_eb_save">
			<?php wp_nonce_field( 'fw_eb_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( '啟用', 'fw-emergency-banner' ); ?></th>
					<td><label><input type="checkbox" name="fw_eb[enabled]" value="1" <?php checked( $b['enabled'] ); ?>> <?php esc_html_e( '在全站最上方顯示這則公告', 'fw-emergency-banner' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="fw-eb-message"><?php esc_html_e( '公告內容', 'fw-emergency-banner' ); ?></label></th>
					<td><textarea id="fw-eb-message" name="fw_eb[message]" rows="3" class="large-text" required><?php echo esc_textarea( $b['message'] ); ?></textarea></td>
				</tr>
				<tr>
					<th scope="row"><label for="fw-eb-level"><?php esc_html_e( '等級', 'fw-emergency-banner' ); ?></label></th>
					<td>
						<select id="fw-eb-level" name="fw_eb[level]">
							<option value="info" <?php selected( $b['level'], 'info' ); ?>><?php esc_html_e( '一般公告（藍）', 'fw-emergency-banner' ); ?></option>
							<option value="warning" <?php selected( $b['level'], 'warning' ); ?>><?php esc_html_e( '重要公告（黃）', 'fw-emergency-banner' ); ?></option>
							<option value="danger" <?php selected( $b['level'], 'danger' ); ?>><?php esc_html_e( '緊急公告（紅）', 'fw-emergency-banner' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="fw-eb-link"><?php esc_html_e( '詳細說明連結（選填）', 'fw-emergency-banner' ); ?></label></th>
					<td><input id="fw-eb-link" type="url" name="fw_eb[link]" value="<?php echo esc_attr( $b['link'] ); ?>" class="regular-text"></td>
				</tr>
				<tr>
					<th scope="row"><label for="fw-eb-start"><?php esc_html_e( '開始時間（選填）', 'fw-emergency-banner' ); ?></label></th>
					<td><input id="fw-eb-start" type="datetime-local" name="fw_eb[start]" value="<?php echo esc_attr( fw_eb_ts_to_local( $b['start'] ) ); ?>"></td>
				</tr>
				<tr>
					<th scope="row"><label for="fw-eb-end"><?php esc_html_e( '結束時間（選填，到時間自動下架）', 'fw-emergency-banner' ); ?></label></th>
					<td><input id="fw-eb-end" type="datetime-local" name="fw_eb[end]" value="<?php echo esc_attr( fw_eb_ts_to_local( $b['end'] ) ); ?>"></td>
				</tr>
			</table>
			<p class="submit">
				<button type="submit" class="button button-primary"><?php esc_html_e( '儲存並發布', 'fw-emergency-banner' ); ?></button>
				<button type="submit" class="button" name="fw_eb_action" value="off" formnovalidate><?php esc_html_e( '立即下架', 'fw-emergency-banner' ); ?></button>
			</p>
		</form>
	</div>
	<?php
}
