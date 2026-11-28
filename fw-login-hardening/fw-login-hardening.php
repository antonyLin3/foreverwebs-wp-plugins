<?php
/**
 * Plugin Name:       FW 登入安全強化
 * Description:       補足政府網站資安要求的登入控管：統一登入錯誤訊息（不透露帳號是否存在）、登入失敗達次數後鎖定該帳號、密碼最短效期、登入紀錄（時間、帳號、來源 IP、結果）。
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            恆遠數位科技有限公司
 * Author URI:        https://foreverwebs.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fw-login-hardening
 */

defined( 'ABSPATH' ) || exit;

const FW_LH_SETTINGS = 'fw_login_hardening';
const FW_LH_LOG      = 'fw_login_hardening_log';
const FW_LH_LOG_MAX  = 500;

function fw_lh_settings(): array {
	$defaults = array(
		'max_fails'    => 5,  // 失敗幾次後鎖定。
		'window_min'   => 15, // 在幾分鐘內累計。
		'lock_min'     => 15, // 鎖定幾分鐘（資通系統防護基準普級：至少 15 分鐘）。
		'min_age_days' => 1,  // 密碼最短效期（天），0 表示不限制。
	);
	$saved = get_option( FW_LH_SETTINGS, array() );
	$s     = wp_parse_args( is_array( $saved ) ? $saved : array(), $defaults );
	return array_map( 'intval', $s );
}

/**
 * 來源 IP。預設只信任 REMOTE_ADDR；網站在反向代理後面時，於 wp-config.php 定義 FW_LH_TRUST_PROXY 為 true，改取 X-Forwarded-For 第一個位址。
 */
function fw_lh_client_ip(): string {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( defined( 'FW_LH_TRUST_PROXY' ) && FW_LH_TRUST_PROXY && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
		$first = trim( explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) )[0] );
		if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
			$ip = $first;
		}
	}
	return (string) apply_filters( 'fw_login_hardening_client_ip', $ip );
}

/**
 * 鎖定的對象是「登入名稱」，不論帳號存不存在都一樣計算，避免從鎖定行為推測帳號是否存在。
 * 用 email 登入且帳號存在時，換成該帳號的 user_login，讓兩種登入方式共用同一個計數。
 */
function fw_lh_key( string $login ): string {
	$login = strtolower( trim( $login ) );
	if ( is_email( $login ) ) {
		$user = get_user_by( 'email', $login );
		if ( $user ) {
			$login = strtolower( $user->user_login );
		}
	}
	return 'fw_lh_' . md5( $login );
}

function fw_lh_state( string $login ): array {
	$state = get_transient( fw_lh_key( $login ) );
	return is_array( $state ) ? $state + array( 'fails' => array(), 'locked_until' => 0 ) : array( 'fails' => array(), 'locked_until' => 0 );
}

function fw_lh_is_locked( string $login, ?int $now = null ): bool {
	$now = $now ?? time();
	return fw_lh_state( $login )['locked_until'] > $now;
}

/**
 * 記一次失敗。回傳更新後的狀態。
 */
function fw_lh_register_fail( string $login, ?int $now = null ): array {
	$now   = $now ?? time();
	$s     = fw_lh_settings();
	$state = fw_lh_state( $login );
	if ( $state['locked_until'] > $now ) {
		return $state;
	}
	$window          = $s['window_min'] * MINUTE_IN_SECONDS;
	$state['fails']  = array_values( array_filter( $state['fails'], static fn( $t ) => $t > $now - $window ) );
	$state['fails'][] = $now;
	if ( count( $state['fails'] ) >= $s['max_fails'] ) {
		$state['locked_until'] = $now + $s['lock_min'] * MINUTE_IN_SECONDS;
		$state['fails']        = array();
	}
	$ttl = max( $window, $state['locked_until'] - $now ) + MINUTE_IN_SECONDS;
	set_transient( fw_lh_key( $login ), $state, $ttl );
	return $state;
}

function fw_lh_clear( string $login ): void {
	delete_transient( fw_lh_key( $login ) );
}

function fw_lh_generic_error(): WP_Error {
	return new WP_Error( 'fw_login_failed', __( '<strong>錯誤：</strong>帳號或密碼不正確，或帳號暫時無法登入。', 'fw-login-hardening' ) );
}

/* ---------- 登入流程 ---------- */

/**
 * 優先序 99：在 WordPress 核心驗證之後執行。
 * 鎖定中一律拒絕（就算密碼正確）；驗證失敗的各種原因統一成同一句話。
 */
function fw_lh_authenticate( $user, $username, $password ) {
	$username = is_string( $username ) ? $username : '';
	if ( '' === $username && '' === (string) $password ) {
		return $user; // 單純開啟登入頁，不是登入嘗試。
	}
	if ( '' !== $username && fw_lh_is_locked( $username ) ) {
		return fw_lh_generic_error();
	}
	if ( is_wp_error( $user ) ) {
		$leaky = array( 'invalid_username', 'invalid_email', 'incorrect_password', 'empty_username', 'empty_password' );
		if ( array_intersect( $leaky, $user->get_error_codes() ) ) {
			return fw_lh_generic_error();
		}
	}
	return $user;
}
add_filter( 'authenticate', 'fw_lh_authenticate', 99, 3 );

function fw_lh_on_fail( $username ): void {
	$username = (string) $username;
	if ( '' === $username ) {
		return;
	}
	$state = fw_lh_register_fail( $username );
	fw_lh_log( $username, $state['locked_until'] > time() ? 'locked' : 'fail' );
}
add_action( 'wp_login_failed', 'fw_lh_on_fail' );

function fw_lh_on_success( $user_login ): void {
	fw_lh_clear( (string) $user_login );
	fw_lh_log( (string) $user_login, 'success' );
}
add_action( 'wp_login', 'fw_lh_on_success' );

/**
 * 忘記密碼：帳號不存在時，WordPress 會顯示「沒有這個帳號」。改成和成功時一樣跳到「請查看信箱」頁面，不透露帳號是否存在。
 */
function fw_lh_lostpassword( $errors, $user_data ): void {
	if ( ! $user_data && is_wp_error( $errors ) && ! $errors->has_errors() ) {
		wp_safe_redirect( add_query_arg( 'checkemail', 'confirm', wp_login_url() ) );
		exit;
	}
}
add_action( 'lostpassword_post', 'fw_lh_lostpassword', 10, 2 );

/* ---------- 密碼最短效期 ---------- */

function fw_lh_mark_changed( int $user_id ): void {
	update_user_meta( $user_id, 'fw_lh_pw_changed', time() );
}

add_action( 'user_register', 'fw_lh_mark_changed' );
add_action(
	'profile_update',
	static function ( $user_id, $old_user_data ) {
		$new = get_userdata( $user_id );
		if ( $new && $old_user_data && $new->user_pass !== $old_user_data->user_pass ) {
			fw_lh_mark_changed( (int) $user_id );
		}
	},
	10,
	2
);
add_action( 'after_password_reset', static fn( $user ) => fw_lh_mark_changed( (int) $user->ID ) );

/**
 * 距上次改密碼還沒到最短效期時，回傳剩餘秒數；可以改則回傳 0。
 */
function fw_lh_min_age_remaining( int $user_id, ?int $now = null ): int {
	$now  = $now ?? time();
	$days = fw_lh_settings()['min_age_days'];
	$last = (int) get_user_meta( $user_id, 'fw_lh_pw_changed', true );
	if ( $days <= 0 || $last <= 0 ) {
		return 0;
	}
	return max( 0, $last + $days * DAY_IN_SECONDS - $now );
}

function fw_lh_min_age_error( int $user_id ): ?WP_Error {
	$left = fw_lh_min_age_remaining( $user_id );
	if ( ! $left ) {
		return null;
	}
	return new WP_Error(
		'fw_password_min_age',
		sprintf(
			/* translators: %s 可再次變更的時間 */
			__( '<strong>錯誤：</strong>密碼變更後需間隔一段時間才能再次變更，請於 %s 之後再試。若有緊急需要，請聯絡網站管理者重設。', 'fw-login-hardening' ),
			wp_date( 'Y-m-d H:i', time() + $left )
		)
	);
}

/**
 * 使用者在個人資料頁改自己的密碼時檢查；管理者替其他人重設不受限制。
 */
add_action(
	'user_profile_update_errors',
	static function ( $errors, $update, $user ) {
		if ( ! $update || empty( $_POST['pass1'] ) || (int) $user->ID !== get_current_user_id() ) { // phpcs:ignore WordPress.Security.NonceVerification -- 核心已驗證。
			return;
		}
		$e = fw_lh_min_age_error( (int) $user->ID );
		if ( $e ) {
			$errors->add( $e->get_error_code(), $e->get_error_message() );
		}
	},
	10,
	3
);

add_action(
	'validate_password_reset',
	static function ( $errors, $user ) {
		if ( $user instanceof WP_User && ! empty( $_POST['pass1'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- 核心已驗證重設金鑰。
			$e = fw_lh_min_age_error( (int) $user->ID );
			if ( $e ) {
				$errors->add( $e->get_error_code(), $e->get_error_message() );
			}
		}
	},
	10,
	2
);

/* ---------- 登入紀錄 ---------- */

function fw_lh_log( string $login, string $result ): void {
	$log = get_option( FW_LH_LOG, array() );
	$log = is_array( $log ) ? $log : array();
	array_unshift(
		$log,
		array(
			't'      => time(),
			'login'  => mb_substr( $login, 0, 100 ),
			'ip'     => fw_lh_client_ip(),
			'result' => $result,
		)
	);
	update_option( FW_LH_LOG, array_slice( $log, 0, FW_LH_LOG_MAX ), false );
}

/* ---------- 後台 ---------- */

add_action(
	'admin_menu',
	static function () {
		add_users_page(
			__( '登入安全', 'fw-login-hardening' ),
			__( '登入安全', 'fw-login-hardening' ),
			'manage_options',
			'fw-login-hardening',
			'fw_lh_page'
		);
	}
);

function fw_lh_handle_post(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( '權限不足。', 'fw-login-hardening' ), 403 );
	}
	check_admin_referer( 'fw_lh_save' );
	$in = (array) wp_unslash( $_POST['fw_lh'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- 下面逐欄轉整數並限制範圍。
	if ( ! empty( $_POST['fw_lh_unlock'] ) ) {
		fw_lh_clear( sanitize_text_field( wp_unslash( $_POST['fw_lh_unlock'] ) ) );
	} else {
		update_option(
			FW_LH_SETTINGS,
			array(
				'max_fails'    => min( 20, max( 3, absint( $in['max_fails'] ?? 5 ) ) ),
				'window_min'   => min( 1440, max( 1, absint( $in['window_min'] ?? 15 ) ) ),
				'lock_min'     => min( 1440, max( 15, absint( $in['lock_min'] ?? 15 ) ) ),
				'min_age_days' => min( 30, absint( $in['min_age_days'] ?? 1 ) ),
			)
		);
	}
	wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'users.php?page=fw-login-hardening' ) ) );
	exit;
}
add_action( 'admin_post_fw_lh_save', 'fw_lh_handle_post' );

function fw_lh_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s      = fw_lh_settings();
	$log    = get_option( FW_LH_LOG, array() );
	$labels = array(
		'success' => __( '成功', 'fw-login-hardening' ),
		'fail'    => __( '失敗', 'fw-login-hardening' ),
		'locked'  => __( '失敗並鎖定', 'fw-login-hardening' ),
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( '登入安全', 'fw-login-hardening' ); ?></h1>
		<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
			<div class="notice notice-success"><p><?php esc_html_e( '已儲存。', 'fw-login-hardening' ); ?></p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="fw_lh_save">
			<?php wp_nonce_field( 'fw_lh_save' ); ?>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><label for="fw-lh-max"><?php esc_html_e( '失敗幾次後鎖定', 'fw-login-hardening' ); ?></label></th>
					<td><input id="fw-lh-max" type="number" min="3" max="20" name="fw_lh[max_fails]" value="<?php echo esc_attr( $s['max_fails'] ); ?>"></td></tr>
				<tr><th scope="row"><label for="fw-lh-window"><?php esc_html_e( '累計期間（分鐘）', 'fw-login-hardening' ); ?></label></th>
					<td><input id="fw-lh-window" type="number" min="1" max="1440" name="fw_lh[window_min]" value="<?php echo esc_attr( $s['window_min'] ); ?>"></td></tr>
				<tr><th scope="row"><label for="fw-lh-lock"><?php esc_html_e( '鎖定時間（分鐘，至少 15）', 'fw-login-hardening' ); ?></label></th>
					<td><input id="fw-lh-lock" type="number" min="15" max="1440" name="fw_lh[lock_min]" value="<?php echo esc_attr( $s['lock_min'] ); ?>"></td></tr>
				<tr><th scope="row"><label for="fw-lh-age"><?php esc_html_e( '密碼最短效期（天，0 為不限制）', 'fw-login-hardening' ); ?></label></th>
					<td><input id="fw-lh-age" type="number" min="0" max="30" name="fw_lh[min_age_days]" value="<?php echo esc_attr( $s['min_age_days'] ); ?>"></td></tr>
			</table>
			<?php submit_button( __( '儲存', 'fw-login-hardening' ) ); ?>
		</form>

		<h2><?php esc_html_e( '解除鎖定', 'fw-login-hardening' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="fw_lh_save">
			<?php wp_nonce_field( 'fw_lh_save' ); ?>
			<label for="fw-lh-unlock"><?php esc_html_e( '帳號或 email', 'fw-login-hardening' ); ?></label>
			<input id="fw-lh-unlock" type="text" name="fw_lh_unlock" required>
			<?php submit_button( __( '解除鎖定', 'fw-login-hardening' ), 'secondary', 'submit', false ); ?>
		</form>

		<h2><?php esc_html_e( '最近的登入紀錄', 'fw-login-hardening' ); ?></h2>
		<table class="widefat striped">
			<thead><tr>
				<th scope="col"><?php esc_html_e( '時間', 'fw-login-hardening' ); ?></th>
				<th scope="col"><?php esc_html_e( '登入名稱', 'fw-login-hardening' ); ?></th>
				<th scope="col"><?php esc_html_e( '來源 IP', 'fw-login-hardening' ); ?></th>
				<th scope="col"><?php esc_html_e( '結果', 'fw-login-hardening' ); ?></th>
			</tr></thead>
			<tbody>
			<?php if ( ! $log ) : ?>
				<tr><td colspan="4"><?php esc_html_e( '尚無紀錄。', 'fw-login-hardening' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( array_slice( (array) $log, 0, 100 ) as $row ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $row['t'] ) ); ?></td>
					<td><?php echo esc_html( $row['login'] ); ?></td>
					<td><?php echo esc_html( $row['ip'] ); ?></td>
					<td><?php echo esc_html( $labels[ $row['result'] ] ?? $row['result'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
}
