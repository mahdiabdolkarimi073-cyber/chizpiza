<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * پنل مدیریت: مدیریت پلن‌ها، تنظیمات پیامک، سوابق اعتبار آگهی‌ها و گزارش پیامک‌ها.
 */
class Perexp_Admin {

	const CAPABILITY = 'manage_options';
	const NONCE      = 'perexp_admin_nonce';

	private $plans;
	private $ads;
	private $logger;
	private $cron;
	private $notices = array();

	public function __construct( Perexp_Plans $plans, Perexp_Ads $ads, Perexp_Logger $logger, Perexp_Cron $cron ) {
		$this->plans  = $plans;
		$this->ads    = $ads;
		$this->logger = $logger;
		$this->cron   = $cron;

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_notices', array( $this, 'render_notices' ) );
	}

	// ------------------------------------------------------------------
	// منو و صفحات
	// ------------------------------------------------------------------

	public function register_menu() {
		add_menu_page(
			'مدیریت پیامک و اعتبار آگهی‌ها',
			'اعتبار و پیامک آگهی',
			self::CAPABILITY,
			'perexp-sms',
			array( $this, 'render_page' ),
			'dashicons-clock',
			56
		);
	}

	public function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'perexp-sms' ) ) {
			return;
		}
		wp_enqueue_style( 'perexp-admin', PESN_PLUGIN_URL . 'assets/css/admin.css', array(), PESN_VERSION );
		wp_enqueue_script( 'perexp-admin', PESN_PLUGIN_URL . 'assets/js/admin.js', array(), PESN_VERSION, true );
		wp_localize_script( 'perexp-admin', 'perexpAdmin', array(
			'confirmDeletePlan'  => 'آیا از حذف این پلن مطمئن هستید؟ سوابق اعتبار آگهی‌های مرتبط حفظ می‌شوند.',
			'confirmDeleteLog'   => 'آیا از حذف این گزارش پیامک مطمئن هستید؟',
			'confirmDeleteAdRec' => 'آیا از حذف این رکورد اعتبار مطمئن هستید؟',
			'testSending'        => 'در حال ارسال پیامک آزمایشی...',
		) );
	}

	public function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'دسترسی مجاز نیست.' );
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'plans';
		$tabs = array(
			'plans'    => 'مدیریت پلن‌ها',
			'settings' => 'تنظیمات پیامک',
			'ads'      => 'اعتبار آگهی‌ها',
			'reports'  => 'گزارش پیامک‌ها',
		);
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'plans';
		}

		echo '<div class="wrap perexp-wrap" dir="rtl">';
		printf( '<h1 class="perexp-title">%s</h1>', esc_html( 'مدیریت پیامک و اعتبار آگهی‌ها' ) );

		// وضعیت اتصال به سامانه.
		$configured = Perexp_SMS_IR::is_configured();
		printf(
			'<div class="perexp-conn-badge %s">%s %s</div>',
			$configured ? 'is-ok' : 'is-warn',
			esc_html( $configured ? 'اتصال به سامانه پیامکی: فعال' : 'اتصال به سامانه پیامکی: تنظیم نشده' ),
			$configured ? '' : '— <a href="' . esc_url( admin_url( 'admin.php?page=perexp-sms&tab=settings' ) ) . '">تنظیم کنید</a>'
		);

		echo '<nav class="nav-tab-wrapper perexp-tabs">';
		foreach ( $tabs as $slug => $label ) {
			$url  = admin_url( 'admin.php?page=perexp-sms&tab=' . $slug );
			$cls  = 'nav-tab' . ( $slug === $tab ? ' nav-tab-active' : '' );
			printf( '<a href="%s" class="%s">%s</a>', esc_url( $url ), esc_attr( $cls ), esc_html( $label ) );
		}
		echo '</nav>';

		switch ( $tab ) {
			case 'settings':
				$this->render_tab_settings();
				break;
			case 'ads':
				$this->render_tab_ads();
				break;
			case 'reports':
				$this->render_tab_reports();
				break;
			default:
				$this->render_tab_plans();
		}

		echo '</div>';
	}

	private function render_notices_inline() {
		foreach ( $this->notices as $notice ) {
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $notice['type'] ),
				esc_html( $notice['text'] )
			);
		}
	}

	public function render_notices() {
		// Notices coming from handle_actions redirects (via query args).
		if ( isset( $_GET['perexp_msg'] ) ) {
			$msg_map = array(
				'plan_created'  => array( 'success', 'پلن جدید با موفقیت ایجاد شد.' ),
				'plan_updated'  => array( 'success', 'پلن با موفقیت به‌روزرسانی شد.' ),
				'plan_deleted'  => array( 'success', 'پلن حذف شد.' ),
				'plan_toggled'  => array( 'success', 'وضعیت پلن تغییر کرد.' ),
				'plan_error'    => array( 'error', isset( $_GET['perexp_err'] ) ? sanitize_text_field( rawurldecode( $_GET['perexp_err'] ) ) : 'خطا در عملیات پلن.' ),
				'settings_ok'   => array( 'success', 'تنظیمات پیامک ذخیره شد.' ),
				'sms_assigned'  => array( 'success', 'پلن برای آگهی ثبت شد و تاریخ انقضا محاسبه گردید.' ),
				'sms_renewed'   => array( 'success', 'آگهی با موفقیت تمدید شد.' ),
				'sms_resend_ok' => array( 'success', 'پیامک با موفقیت ارسال شد.' ),
				'sms_resend_err'=> array( 'error', isset( $_GET['perexp_err'] ) ? sanitize_text_field( rawurldecode( $_GET['perexp_err'] ) ) : 'ارسال پیامک ناموفق بود.' ),
				'log_deleted'   => array( 'success', 'گزارش حذف شد.' ),
				'ad_rec_deleted'=> array( 'success', 'رکورد اعتبار حذف شد.' ),
			);
			$key = sanitize_key( wp_unslash( $_GET['perexp_msg'] ) );
			if ( isset( $msg_map[ $key ] ) ) {
				printf(
					'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
					esc_attr( $msg_map[ $key ][0] ),
					esc_html( $msg_map[ $key ][1] )
				);
			}
		}
	}

	// ------------------------------------------------------------------
	// پردازش اکشن‌ها
	// ------------------------------------------------------------------

	public function handle_actions() {
		if ( ! is_admin() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		if ( ! isset( $_POST['perexp_action'] ) ) {
			return;
		}

		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ), 'perexp_save' ) ) {
			wp_die( 'نشست شما منقضی شده است. صفحه را دوباره بارگذاری کنید.' );
		}

		$action = sanitize_key( wp_unslash( $_POST['perexp_action'] ) );
		$tab    = isset( $_POST['perexp_tab'] ) ? sanitize_key( wp_unslash( $_POST['perexp_tab'] ) ) : 'plans';
		$base   = admin_url( 'admin.php?page=perexp-sms&tab=' . $tab );

		switch ( $action ) {

			case 'save_plan':
				$id   = isset( $_POST['plan_id'] ) ? absint( $_POST['plan_id'] ) : 0;
				$data = array(
					'plan_name'       => isset( $_POST['plan_name'] ) ? wp_unslash( $_POST['plan_name'] ) : '',
					'description'     => isset( $_POST['description'] ) ? wp_unslash( $_POST['description'] ) : '',
					'duration_months' => isset( $_POST['duration_months'] ) ? $_POST['duration_months'] : 0,
					'is_active'       => isset( $_POST['is_active'] ) ? 1 : 0,
				);

				$result = $id > 0 ? $this->plans->update( $id, $data ) : $this->plans->create( $data );

				if ( is_wp_error( $result ) ) {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'plan_error', 'perexp_err' => rawurlencode( $result->get_error_message() ) ), $base ) );
				} else {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => $id > 0 ? 'plan_updated' : 'plan_created' ), $base ) );
				}
				exit;

			case 'delete_plan':
				$id = isset( $_POST['plan_id'] ) ? absint( $_POST['plan_id'] ) : 0;
				$this->plans->delete( $id );
				wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'plan_deleted' ), $base ) );
				exit;

			case 'toggle_plan':
				$id     = isset( $_POST['plan_id'] ) ? absint( $_POST['plan_id'] ) : 0;
				$active = isset( $_POST['plan_active'] ) ? ( '1' === $_POST['plan_active'] ) : false;
				$this->plans->toggle_active( $id, ! $active );
				wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'plan_toggled' ), $base ) );
				exit;

			case 'save_sms_settings':
				Perexp_Admin::seed_default_sms_text();
				$template = isset( $_POST['perexp_sms_default_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['perexp_sms_default_text'] ) ) : '';
				update_option( 'perexp_sms_default_text', $template );

				$api_key = isset( $_POST['perexp_sms_ir_api_key'] ) ? trim( wp_unslash( $_POST['perexp_sms_ir_api_key'] ) ) : '';
				if ( '' !== $api_key && false === strpos( $api_key, '•' ) ) {
					Perexp_SMS_IR::set_api_key( $api_key );
				}

				$line = isset( $_POST['perexp_sms_ir_line'] ) ? sanitize_text_field( wp_unslash( $_POST['perexp_sms_ir_line'] ) ) : '';
				update_option( Perexp_SMS_IR::OPTION_LINE, $line );

				wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'settings_ok' ), $base ) );
				exit;

			case 'test_connection':
				$result = Perexp_SMS_IR::test_connection();
				if ( ! empty( $result['success'] ) ) {
					update_option( 'perexp_connection_status', 'connected' );
					update_option( 'perexp_available_lines', $result['lines'] ?? array() );
					$this->notices[] = array( 'type' => 'success', 'text' => 'اتصال برقرار است. خطوط فعال: ' . implode( ' , ', (array) ( $result['lines'] ?? array() ) ) );
				} else {
					update_option( 'perexp_connection_status', 'failed' );
					$this->notices[] = array( 'type' => 'error', 'text' => 'اتصال ناموفق: ' . $result['error'] );
				}
				break;

			case 'send_test_sms':
				$phone   = isset( $_POST['test_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['test_phone'] ) ) : '';
				$message = 'پیامک آزمایشی از ' . get_bloginfo( 'name' ) . ' — افزونه مدیریت اعتبار آگهی‌ها';

				$log_id = $this->logger->record(
					array(
						'ad_title' => 'پیامک آزمایشی',
						'phone'    => $phone,
						'message'  => $message,
						'status'   => 'pending',
					)
				);

				$result = Perexp_SMS_IR::send( $phone, $message );
				if ( ! empty( $result['success'] ) ) {
					$this->logger->mark_sent( $log_id, $result['message_id'] );
					$this->notices[] = array( 'type' => 'success', 'text' => 'پیامک آزمایشی با موفقیت ارسال شد.' );
				} else {
					$this->logger->mark_failed( $log_id, $result['error'] );
					$this->notices[] = array( 'type' => 'error', 'text' => 'ارسال آزمایشی ناموفق: ' . $result['error'] );
				}
				break;

			case 'assign_plan_to_ad':
				$args = array(
					'ad_id'    => isset( $_POST['ad_id'] ) ? $_POST['ad_id'] : 0,
					'ad_title' => isset( $_POST['ad_title'] ) ? wp_unslash( $_POST['ad_title'] ) : '',
					'user_id'  => isset( $_POST['user_id'] ) ? $_POST['user_id'] : 0,
					'phone'    => isset( $_POST['phone'] ) ? wp_unslash( $_POST['phone'] ) : '',
					'plan_id'  => isset( $_POST['plan_id'] ) ? $_POST['plan_id'] : 0,
				);
				$result = $this->ads->assign_plan( $args );

				if ( is_wp_error( $result ) ) {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'plan_error', 'perexp_err' => rawurlencode( $result->get_error_message() ) ), admin_url( 'admin.php?page=perexp-sms&tab=ads' ) ) );
				} else {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'sms_assigned' ), admin_url( 'admin.php?page=perexp-sms&tab=ads' ) ) );
				}
				exit;

			case 'renew_ad':
				$record_id = isset( $_POST['record_id'] ) ? absint( $_POST['record_id'] ) : 0;
				$plan_id   = isset( $_POST['renew_plan_id'] ) ? absint( $_POST['renew_plan_id'] ) : 0;
				$result    = $this->ads->renew( $record_id, $plan_id );

				if ( is_wp_error( $result ) ) {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'plan_error', 'perexp_err' => rawurlencode( $result->get_error_message() ) ), admin_url( 'admin.php?page=perexp-sms&tab=ads' ) ) );
				} else {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'sms_renewed' ), admin_url( 'admin.php?page=perexp-sms&tab=ads' ) ) );
				}
				exit;

			case 'resend_sms':
				$record_id = isset( $_POST['record_id'] ) ? absint( $_POST['record_id'] ) : 0;
				$record    = $this->ads->get( $record_id );

				if ( ! $record ) {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'sms_resend_err', 'perexp_err' => rawurlencode( 'رکورد یافت نشد.' ) ), $base ) );
					exit;
				}

				$result = $this->cron->send_expiry_sms( $record );
				if ( ! empty( $result['success'] ) ) {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'sms_resend_ok' ), $base ) );
				} else {
					wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'sms_resend_err', 'perexp_err' => rawurlencode( $result['error'] ) ), $base ) );
				}
				exit;

			case 'delete_ad_record':
				$id = isset( $_POST['record_id'] ) ? absint( $_POST['record_id'] ) : 0;
				$this->ads->delete( $id );
				wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'ad_rec_deleted' ), admin_url( 'admin.php?page=perexp-sms&tab=ads' ) ) );
				exit;

			case 'delete_log':
				$id = isset( $_POST['log_id'] ) ? absint( $_POST['log_id'] ) : 0;
				$this->logger->delete( $id );
				wp_safe_redirect( add_query_arg( array( 'perexp_msg' => 'log_deleted' ), admin_url( 'admin.php?page=perexp-sms&tab=reports' ) ) );
				exit;
		}
	}

	public static function seed_default_sms_text() {
		if ( false === get_option( 'perexp_sms_default_text' ) ) {
			add_option( 'perexp_sms_default_text', 'کاربر گرامی، اعتبار آگهی شما به پایان رسیده است. جهت تمدید آگهی خود وارد حساب کاربری‌تان شوید.' );
		}
	}

	// ------------------------------------------------------------------
	// تب پلن‌ها
	// ------------------------------------------------------------------

	private function render_tab_plans() {
		$editing = null;
		if ( isset( $_GET['edit_plan'] ) ) {
			$editing = $this->plans->get( absint( $_GET['edit_plan'] ) );
		}

		$this->render_notices_inline();
		?>
		<div class="perexp-grid">
			<div class="perexp-card">
				<h2><?php echo esc_html( $editing ? 'ویرایش پلن' : 'افزودن پلن جدید' ); ?></h2>
				<form method="post">
					<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
					<input type="hidden" name="perexp_action" value="save_plan">
					<input type="hidden" name="perexp_tab" value="plans">
					<input type="hidden" name="plan_id" value="<?php echo esc_attr( $editing ? $editing['id'] : 0 ); ?>">

					<table class="form-table perexp-form-table">
						<tr>
							<th><label for="plan_name">نام پلن <span class="required">*</span></label></th>
							<td>
								<input type="text" id="plan_name" name="plan_name" class="regular-text" required
									value="<?php echo esc_attr( $editing['plan_name'] ?? '' ); ?>" placeholder="مثال: پلن ۳ ماهه">
							</td>
						</tr>
						<tr>
							<th><label for="duration_months">مدت (ماه) <span class="required">*</span></label></th>
							<td>
								<input type="number" id="duration_months" name="duration_months" min="1" max="120" step="1" required
									value="<?php echo esc_attr( $editing['duration_months'] ?? 3 ); ?>">
								<p class="description">مدت دلخواه قابل تعریف است؛ محدود به ۳، ۶، ۹ و ۱۲ ماه نیست.</p>
							</td>
						</tr>
						<tr>
							<th><label for="description">توضیحات</label></th>
							<td><textarea id="description" name="description" rows="3" class="large-text"><?php echo esc_textarea( $editing['description'] ?? '' ); ?></textarea></td>
						</tr>
						<tr>
							<th><label for="is_active">وضعیت</label></th>
							<td>
								<label class="perexp-switch">
									<input type="checkbox" id="is_active" name="is_active" value="1" <?php checked( ( $editing['is_active'] ?? 1 ), 1 ); ?>>
									<span class="perexp-slider"></span>
									<span class="perexp-switch-label">فعال</span>
								</label>
							</td>
						</tr>
					</table>

					<p class="submit">
						<button type="submit" class="button button-primary perexp-btn"><?php echo esc_html( $editing ? 'ذخیره تغییرات' : 'افزودن پلن' ); ?></button>
						<?php if ( $editing ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=perexp-sms&tab=plans' ) ); ?>" class="button">انصراف</a>
						<?php endif; ?>
					</p>
				</form>
			</div>

			<div class="perexp-card">
				<h2>پلن‌های تعریف‌شده</h2>
				<?php $all_plans = $this->plans->get_all(); ?>
				<?php if ( empty( $all_plans ) ) : ?>
					<p class="perexp-empty">هنوز پلنی تعریف نشده است. از فرم روبه‌رو اولین پلن را اضافه کنید.</p>
				<?php else : ?>
					<table class="widefat perexp-table">
						<thead>
							<tr>
								<th>نام پلن</th>
								<th>مدت</th>
								<th>توضیحات</th>
								<th>وضعیت</th>
								<th>عملیات</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $all_plans as $plan ) : ?>
								<tr>
									<td><strong><?php echo esc_html( $plan['plan_name'] ); ?></strong></td>
									<td><?php echo esc_html( Perexp_Jalali::to_persian_digits( $plan['duration_months'] ) ); ?> ماه</td>
									<td><?php echo esc_html( $plan['description'] ?: '—' ); ?></td>
									<td>
										<span class="perexp-badge <?php echo $plan['is_active'] ? 'is-ok' : 'is-warn'; ?>">
											<?php echo esc_html( $plan['is_active'] ? 'فعال' : 'غیرفعال' ); ?>
										</span>
									</td>
									<td class="perexp-actions">
										<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=perexp-sms&tab=plans&edit_plan=' . (int) $plan['id'] ) ); ?>">ویرایش</a>
										<form method="post" style="display:inline" onsubmit="return confirm(perexpAdmin.confirmDeletePlan);">
											<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
											<input type="hidden" name="perexp_action" value="delete_plan">
											<input type="hidden" name="perexp_tab" value="plans">
											<input type="hidden" name="plan_id" value="<?php echo esc_attr( $plan['id'] ); ?>">
											<button type="submit" class="button button-small perexp-btn-danger">حذف</button>
										</form>
										<form method="post" style="display:inline">
											<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
											<input type="hidden" name="perexp_action" value="toggle_plan">
											<input type="hidden" name="perexp_tab" value="plans">
											<input type="hidden" name="plan_id" value="<?php echo esc_attr( $plan['id'] ); ?>">
											<input type="hidden" name="plan_active" value="<?php echo esc_attr( $plan['is_active'] ? '1' : '0' ); ?>">
											<button type="submit" class="button button-small">
												<?php echo esc_html( $plan['is_active'] ? 'غیرفعال کن' : 'فعال کن' ); ?>
											</button>
										</form>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	// ------------------------------------------------------------------
	// تب تنظیمات پیامک
	// ------------------------------------------------------------------

	private function render_tab_settings() {
		$masked_key = get_option( Perexp_SMS_IR::OPTION_MASKED, '' );
		$line       = get_option( Perexp_SMS_IR::OPTION_LINE, '' );
		$template   = get_option( 'perexp_sms_default_text', '' );
		$has_key    = '' !== Perexp_SMS_IR::get_api_key();
		$conn_status = get_option( 'perexp_connection_status', '' );

		$this->render_notices_inline();
		?>
		<div class="perexp-grid">
			<div class="perexp-card">
				<h2>اتصال به سامانه پیامکی SMS.ir</h2>

				<div class="perexp-conn-state">
					<?php if ( $has_key && 'connected' === $conn_status ) : ?>
						<span class="perexp-badge is-ok">وضعیت اتصال: برقرار</span>
					<?php elseif ( $has_key ) : ?>
						<span class="perexp-badge is-warn">وضعیت اتصال: کلید ثبت شده — برای بررسی، دکمه «بررسی اتصال» را بزنید.</span>
					<?php else : ?>
						<span class="perexp-badge is-warn">وضعیت اتصال: تنظیم نشده</span>
					<?php endif; ?>
				</div>

				<form method="post">
					<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
					<input type="hidden" name="perexp_action" value="save_sms_settings">
					<input type="hidden" name="perexp_tab" value="settings">

					<table class="form-table perexp-form-table">
						<tr>
							<th><label for="perexp_sms_ir_api_key">کلید API</label></th>
							<td>
								<input type="password" id="perexp_sms_ir_api_key" name="perexp_sms_ir_api_key" class="regular-text"
									value="" placeholder="<?php echo esc_attr( $has_key ? 'کلید ذخیره‌شده: ' . $masked_key : 'کلید API سامانه SMS.ir را وارد کنید' ); ?>" autocomplete="new-password">
								<p class="description">
									کلید API به‌صورت رمزنگاری‌شده ذخیره می‌شود و در هیچ بخش عمومی سایت نمایش داده نمی‌شود.
									برای تغییر، کلید جدید را وارد کنید؛ در غیر این صورت این فیلد را خالی بگذارید.
								</p>
							</td>
						</tr>
						<tr>
							<th><label for="perexp_sms_ir_line">شماره خط ارسال</label></th>
							<td>
								<input type="text" id="perexp_sms_ir_line" name="perexp_sms_ir_line" class="regular-text" dir="ltr"
									value="<?php echo esc_attr( $line ); ?>" placeholder="مثال: 3000xxxxxxxx">
							</td>
						</tr>
					</table>

					<p class="submit">
						<button type="submit" class="button button-primary perexp-btn">ذخیره تنظیمات</button>
					</p>
				</form>

				<form method="post" style="margin-top:8px">
					<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
					<input type="hidden" name="perexp_action" value="test_connection">
					<input type="hidden" name="perexp_tab" value="settings">
					<button type="submit" class="button perexp-btn">بررسی اتصال</button>
				</form>

				<hr>

				<h3>ارسال پیامک آزمایشی</h3>
				<form method="post">
					<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
					<input type="hidden" name="perexp_action" value="send_test_sms">
					<input type="hidden" name="perexp_tab" value="settings">
					<table class="form-table perexp-form-table">
						<tr>
							<th><label for="test_phone">شماره موبایل</label></th>
							<td><input type="text" id="test_phone" name="test_phone" dir="ltr" placeholder="09123456789" required></td>
						</tr>
					</table>
					<p class="submit">
						<button type="submit" class="button perexp-btn">ارسال پیامک آزمایشی</button>
					</p>
				</form>
			</div>

			<div class="perexp-card">
				<h2>متن پیش‌فرض پیامک پایان اعتبار</h2>
				<form method="post">
					<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
					<input type="hidden" name="perexp_action" value="save_sms_settings">
					<input type="hidden" name="perexp_tab" value="settings">

					<p>
						<label for="perexp_sms_default_text"><strong>متن پیامک:</strong></label>
					</p>
					<textarea name="perexp_sms_default_text" id="perexp_sms_default_text" rows="5" class="large-text" required><?php echo esc_textarea( $template ); ?></textarea>

					<p class="description">متغیرهای پویا:</p>
					<div class="perexp-vars">
						<?php
						$vars = array(
							'{user_name}'   => 'نام کاربر',
							'{phone}'       => 'شماره موبایل',
							'{ad_title}'    => 'عنوان آگهی',
							'{plan_name}'   => 'نام پلن',
							'{start_date}'  => 'تاریخ شروع',
							'{expiry_date}' => 'تاریخ پایان',
							'{site_name}'   => 'نام سایت',
						);
						foreach ( $vars as $var => $desc ) {
							printf( '<button type="button" class="button button-small perexp-var" data-var="%1$s" title="%2$s">%1$s</button>', esc_attr( $var ), esc_attr( $desc ) );
						}
						?>
					</div>
					<p class="description">روی هر متغیر کلیک کنید تا به انتهای متن پیامک اضافه شود.</p>

					<p class="description"><strong>پیش‌نمایش:</strong></p>
					<div class="perexp-preview" id="perexp-sms-preview">
						<?php
						echo esc_html(
							str_replace(
								array( '{user_name}', '{phone}', '{ad_title}', '{plan_name}', '{start_date}', '{expiry_date}', '{site_name}' ),
								array( 'کاربر نمونه', '09123456789', 'آگهی نمونه', 'پلن ۳ ماهه', Perexp_Jalali::display( date( 'Y-m-d', strtotime( '-1 month' ) ) ), Perexp_Jalali::display( date( 'Y-m-d' ) ), get_bloginfo( 'name' ) ),
								$template
							)
						);
						?>
					</div>

					<p class="submit">
						<button type="submit" class="button button-primary perexp-btn">ذخیره متن پیامک</button>
					</p>
				</form>
			</div>
		</div>
		<?php
	}

	// ------------------------------------------------------------------
	// تب اعتبار آگهی‌ها
	// ------------------------------------------------------------------

	private function render_tab_ads() {
		$this->render_notices_inline();

		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$status  = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$sms     = isset( $_GET['sms'] ) ? sanitize_key( $_GET['sms'] ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		$result = $this->ads->query(
			array(
				'search'   => $search,
				'status'   => $status,
				'sms'      => $sms,
				'per_page' => 20,
				'paged'    => $paged,
			)
		);
		$rows  = $result['rows'];
		$total = $result['total'];
		$pages = max( 1, (int) ceil( $total / 20 ) );

		$status_labels = $this->ads->get_status_labels();
		$sms_labels    = $this->ads->get_sms_status_labels();
		$active_plans  = $this->plans->get_all( true );
		?>
		<div class="perexp-card">
			<h2>پلن‌های ثبت‌شده برای آگهی‌ها</h2>

			<form method="get" class="perexp-filters">
				<input type="hidden" name="page" value="perexp-sms">
				<input type="hidden" name="tab" value="ads">
				<input type="search" name="s" placeholder="جستجو بر اساس عنوان آگهی یا شماره موبایل..." value="<?php echo esc_attr( $search ); ?>" class="regular-text">
				<select name="status">
					<option value="">همه وضعیت‌های اعتبار</option>
					<?php foreach ( $status_labels as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $status, $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<select name="sms">
					<option value="">همه وضعیت‌های پیامک</option>
					<?php foreach ( $sms_labels as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $sms, $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button perexp-btn">اعمال فیلتر</button>
			</form>

			<?php if ( empty( $rows ) ) : ?>
				<p class="perexp-empty">رکوردی یافت نشد. برای ثبت پلن برای آگهی، از فرم پایین استفاده کنید.</p>
			<?php else : ?>
				<table class="widefat perexp-table">
					<thead>
						<tr>
							<th>عنوان آگهی</th>
							<th>شماره موبایل</th>
							<th>پلن</th>
							<th>تاریخ شروع</th>
							<th>تاریخ پایان</th>
							<th>وضعیت اعتبار</th>
							<th>وضعیت پیامک</th>
							<th>عملیات</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td><strong><?php echo esc_html( $row['ad_title'] ?: 'آگهی #' . $row['ad_id'] ); ?></strong></td>
								<td dir="ltr"><?php echo esc_html( $row['phone'] ); ?></td>
								<td><?php echo esc_html( $row['plan_name'] ); ?></td>
								<td><?php echo esc_html( Perexp_Jalali::display( $row['start_date_g'] ) ); ?></td>
								<td><?php echo esc_html( Perexp_Jalali::display( $row['expiry_date_g'] ) ); ?></td>
								<td><span class="perexp-badge perexp-status-<?php echo esc_attr( $row['credit_status'] ); ?>"><?php echo esc_html( $status_labels[ $row['credit_status'] ] ?? $row['credit_status'] ); ?></span></td>
								<td><span class="perexp-badge perexp-sms-<?php echo esc_attr( $row['sms_status'] ); ?>"><?php echo esc_html( $sms_labels[ $row['sms_status'] ] ?? $row['sms_status'] ); ?></span></td>
								<td class="perexp-actions">
									<?php if ( 'renewed' !== $row['credit_status'] ) : ?>
										<details class="perexp-details">
											<summary class="button button-small">تمدید</summary>
											<form method="post" class="perexp-inline-form">
												<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
												<input type="hidden" name="perexp_action" value="renew_ad">
												<input type="hidden" name="perexp_tab" value="ads">
												<input type="hidden" name="record_id" value="<?php echo esc_attr( $row['id'] ); ?>">
												<select name="renew_plan_id" required>
													<?php foreach ( $active_plans as $plan ) : ?>
														<option value="<?php echo esc_attr( $plan['id'] ); ?>"><?php echo esc_html( $plan['plan_name'] ); ?></option>
													<?php endforeach; ?>
												</select>
												<button type="submit" class="button button-small button-primary">ثبت تمدید</button>
											</form>
										</details>
									<?php endif; ?>

									<?php if ( in_array( $row['sms_status'], array( 'failed', 'pending' ), true ) && 'renewed' !== $row['credit_status'] ) : ?>
										<form method="post" style="display:inline" onsubmit="return confirm('پیامک برای این آگهی ارسال شود؟');">
											<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
											<input type="hidden" name="perexp_action" value="resend_sms">
											<input type="hidden" name="perexp_tab" value="ads">
											<input type="hidden" name="record_id" value="<?php echo esc_attr( $row['id'] ); ?>">
											<button type="submit" class="button button-small">ارسال/تلاش مجدد پیامک</button>
										</form>
									<?php endif; ?>

									<details class="perexp-details">
										<summary class="button button-small perexp-btn-danger">حذف</summary>
										<form method="post" class="perexp-inline-form">
											<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
											<input type="hidden" name="perexp_action" value="delete_ad_record">
											<input type="hidden" name="perexp_tab" value="ads">
											<input type="hidden" name="record_id" value="<?php echo esc_attr( $row['id'] ); ?>">
											<button type="submit" class="button button-small perexp-btn-danger">تأیید حذف</button>
										</form>
									</details>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php if ( $pages > 1 ) : ?>
					<div class="perexp-pagination">
						<?php
						for ( $i = 1; $i <= $pages; $i++ ) {
							$url = add_query_arg(
								array( 'paged' => $i, 's' => $search, 'status' => $status, 'sms' => $sms ),
								admin_url( 'admin.php?page=perexp-sms&tab=ads' )
							);
							printf(
								'<a href="%s" class="button button-small %s">%s</a> ',
								esc_url( $url ),
								$i === $paged ? 'button-primary' : '',
								esc_html( Perexp_Jalali::to_persian_digits( $i ) )
							);
						}
						?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>

		<div class="perexp-card">
			<h2>ثبت پلن برای آگهی</h2>
			<p class="description">با ثبت این فرم، تاریخ شروع و پایان اعتبار به‌صورت خودکار محاسبه و در دیتابیس ذخیره می‌شود. همچنین وضعیت پیامک پایان اعتبار به «در انتظار ارسال» تغییر می‌کند.</p>

			<form method="post">
				<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
				<input type="hidden" name="perexp_action" value="assign_plan_to_ad">
				<input type="hidden" name="perexp_tab" value="ads">

				<table class="form-table perexp-form-table">
					<tr>
						<th><label for="ad_id">شناسه آگهی <span class="required">*</span></label></th>
						<td><input type="number" id="ad_id" name="ad_id" min="1" required></td>
					</tr>
					<tr>
						<th><label for="ad_title">عنوان آگهی</label></th>
						<td><input type="text" id="ad_title" name="ad_title" class="regular-text"></td>
					</tr>
					<tr>
						<th><label for="user_id">شناسه کاربر <span class="required">*</span></label></th>
						<td><input type="number" id="user_id" name="user_id" min="1" required></td>
					</tr>
					<tr>
						<th><label for="phone">شماره موبایل <span class="required">*</span></label></th>
						<td><input type="text" id="phone" name="phone" dir="ltr" placeholder="09123456789" required></td>
					</tr>
					<tr>
						<th><label for="plan_id">پلن <span class="required">*</span></label></th>
						<td>
							<select id="plan_id" name="plan_id" required>
								<option value="">— انتخاب پلن —</option>
								<?php foreach ( $active_plans as $plan ) : ?>
									<option value="<?php echo esc_attr( $plan['id'] ); ?>">
										<?php echo esc_html( $plan['plan_name'] . ' (' . Perexp_Jalali::to_persian_digits( $plan['duration_months'] ) . ' ماه)' ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
				</table>

				<p class="submit">
					<button type="submit" class="button button-primary perexp-btn">ثبت پلن برای آگهی</button>
				</p>
			</form>
		</div>
		<?php
	}

	// ------------------------------------------------------------------
	// تب گزارش پیامک‌ها
	// ------------------------------------------------------------------

	private function render_tab_reports() {
		$this->render_notices_inline();

		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$status  = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		$result = $this->logger->query(
			array(
				'search'   => $search,
				'status'   => $status,
				'per_page' => 20,
				'paged'    => $paged,
			)
		);
		$rows  = $result['rows'];
		$total = $result['total'];
		$pages = max( 1, (int) ceil( $total / 20 ) );
		$stats = $this->logger->stats();
		?>
		<div class="perexp-card">
			<h2>گزارش پیامک‌ها</h2>

			<div class="perexp-stats">
				<div class="perexp-stat">
					<span class="perexp-stat-num"><?php echo esc_html( Perexp_Jalali::to_persian_digits( $stats['total'] ) ); ?></span>
					<span class="perexp-stat-label">کل پیامک‌ها</span>
				</div>
				<div class="perexp-stat">
					<span class="perexp-stat-num is-ok"><?php echo esc_html( Perexp_Jalali::to_persian_digits( $stats['sent'] ) ); ?></span>
					<span class="perexp-stat-label">ارسال موفق</span>
				</div>
				<div class="perexp-stat">
					<span class="perexp-stat-num is-err"><?php echo esc_html( Perexp_Jalali::to_persian_digits( $stats['failed'] ) ); ?></span>
					<span class="perexp-stat-label">ناموفق</span>
				</div>
			</div>

			<form method="get" class="perexp-filters">
				<input type="hidden" name="page" value="perexp-sms">
				<input type="hidden" name="tab" value="reports">
				<input type="search" name="s" placeholder="جستجو در شماره، عنوان آگهی یا متن پیامک..." value="<?php echo esc_attr( $search ); ?>" class="regular-text">
				<select name="status">
					<option value="">همه وضعیت‌ها</option>
					<option value="sent" <?php selected( $status, 'sent' ); ?>>ارسال‌شده</option>
					<option value="failed" <?php selected( $status, 'failed' ); ?>>ناموفق</option>
					<option value="pending" <?php selected( $status, 'pending' ); ?>>در انتظار ارسال</option>
				</select>
				<button type="submit" class="button perexp-btn">اعمال فیلتر</button>
			</form>

			<?php if ( empty( $rows ) ) : ?>
				<p class="perexp-empty">گزارشی یافت نشد.</p>
			<?php else : ?>
				<table class="widefat perexp-table">
					<thead>
						<tr>
							<th>شماره گیرنده</th>
							<th>عنوان آگهی</th>
							<th>متن پیامک</th>
							<th>تاریخ ارسال</th>
							<th>وضعیت</th>
							<th>علت خطا</th>
							<th>عملیات</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td dir="ltr"><?php echo esc_html( $row['phone'] ); ?></td>
								<td><?php echo esc_html( $row['ad_title'] ?: '—' ); ?></td>
								<td class="perexp-msg-cell"><?php echo esc_html( mb_substr( $row['message'] ?? '', 0, 80 ) ); ?><?php echo mb_strlen( $row['message'] ?? '' ) > 80 ? '…' : ''; ?></td>
								<td><?php echo esc_html( $row['sent_at'] ? Perexp_Jalali::format_jalali( $row['sent_at'], true ) : '—' ); ?></td>
								<td>
									<span class="perexp-badge perexp-log-<?php echo esc_attr( $row['status'] ); ?>">
										<?php
										$log_labels = array(
											'sent'    => 'ارسال‌شده',
											'failed'  => 'ناموفق',
											'pending' => 'در انتظار',
										);
										echo esc_html( $log_labels[ $row['status'] ] ?? $row['status'] );
										?>
									</span>
								</td>
								<td class="perexp-msg-cell"><?php echo esc_html( $row['error_message'] ?: '—' ); ?></td>
								<td>
									<form method="post" onsubmit="return confirm(perexpAdmin.confirmDeleteLog);">
										<?php wp_nonce_field( 'perexp_save', self::NONCE ); ?>
										<input type="hidden" name="perexp_action" value="delete_log">
										<input type="hidden" name="perexp_tab" value="reports">
										<input type="hidden" name="log_id" value="<?php echo esc_attr( $row['id'] ); ?>">
										<button type="submit" class="button button-small perexp-btn-danger">حذف</button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php if ( $pages > 1 ) : ?>
					<div class="perexp-pagination">
						<?php
						for ( $i = 1; $i <= $pages; $i++ ) {
							$url = add_query_arg(
								array( 'paged' => $i, 's' => $search, 'status' => $status ),
								admin_url( 'admin.php?page=perexp-sms&tab=reports' )
							);
							printf(
								'<a href="%s" class="button button-small %s">%s</a> ',
								esc_url( $url ),
								$i === $paged ? 'button-primary' : '',
								esc_html( Perexp_Jalali::to_persian_digits( $i ) )
							);
						}
						?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
