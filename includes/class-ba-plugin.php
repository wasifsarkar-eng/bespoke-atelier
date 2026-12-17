<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BA_Plugin {
	const OPTION_KEY = 'ba_settings';
	const PAGE_SLUG  = 'bespoke-atelier';
	const SESSION_KEY = 'ba_pending_atelier';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public static function activate() {
		if ( ! get_option( self::OPTION_KEY ) ) {
			add_option(
				self::OPTION_KEY,
				array(
					'replicate_api_key'  => '',
					'conversation_model' => 'google/gemini-3.1-pro',
					'image_model'        => 'google/nano-banana',
					'product_id'         => 0,
				)
			);
		}

		$page = get_page_by_path( self::PAGE_SLUG );

		if ( ! $page ) {
			wp_insert_post(
				array(
					'post_title'   => 'Bespoke Atelier',
					'post_name'    => self::PAGE_SLUG,
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_content' => '[bespoke_atelier]',
				)
			);
		}
	}

	private function __construct() {
		$this->maybe_migrate_settings();

		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_product_tailoring_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_shortcode( 'bespoke_atelier', array( $this, 'render_shortcode' ) );
		add_shortcode( 'ba_report_landing', array( $this, 'render_report_landing_shortcode' ) );
		add_filter( 'theme_page_templates', array( $this, 'register_page_templates' ) );
		add_filter( 'template_include', array( $this, 'load_page_template' ) );
		add_action( 'woocommerce_before_add_to_cart_form', array( $this, 'render_tailoring_selection_summary' ), 5 );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render_tailoring_form' ), 8 );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render_tailoring_hidden_fields' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_atelier_selection' ), 20, 3 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_tailoring_fields' ), 25, 3 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'capture_atelier_cart_item_data' ), 20, 2 );
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'capture_tailoring_cart_item_data' ), 25, 2 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'render_cart_item_data' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_order_item_meta' ), 10, 4 );
	}

	public function register_admin_menu() {
		add_menu_page(
			__( 'Bespoke Atelier', 'bespoke-atelier' ),
			__( 'Bespoke Atelier', 'bespoke-atelier' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_settings_page' ),
			'dashicons-art',
			58
		);
	}

	public function register_settings() {
		register_setting(
			'ba_settings_group',
			self::OPTION_KEY,
			array(
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => array(
					'replicate_api_key'  => '',
					'conversation_model' => 'google/gemini-3.1-pro',
					'image_model'        => 'google/nano-banana',
					'product_id'         => 0,
				),
			)
		);
	}

	public function sanitize_settings( $input ) {
		$api_key            = sanitize_text_field( $input['replicate_api_key'] ?? '' );
		$conversation_model = sanitize_text_field( $input['conversation_model'] ?? 'google/gemini-3.1-pro' );
		$image_model        = sanitize_text_field( $input['image_model'] ?? 'google/nano-banana' );

		if ( $this->looks_like_token( $conversation_model ) ) {
			$conversation_model = 'google/gemini-3.1-pro';
		}

		if ( $this->looks_like_token( $image_model ) ) {
			$image_model = 'google/nano-banana';
		}

		if ( '' !== $api_key ) {
			if ( $conversation_model === $api_key ) {
				$conversation_model = 'google/gemini-3.1-pro';
			}

			if ( $image_model === $api_key ) {
				$image_model = 'google/nano-banana';
			}
		}

		return array(
			'replicate_api_key'  => $api_key,
			'conversation_model' => $conversation_model,
			'image_model'        => $image_model,
			'product_id'         => absint( $input['product_id'] ?? 0 ),
		);
	}

	public function render_settings_page() {
		$settings = get_option( self::OPTION_KEY, array() );
		$page     = get_page_by_path( self::PAGE_SLUG );
		$page_url = $page ? get_permalink( $page ) : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Bespoke Atelier', 'bespoke-atelier' ); ?></h1>
			<p><?php esc_html_e( 'Configure Replicate and publish the atelier experience with the shortcode below.', 'bespoke-atelier' ); ?></p>

			<p><code>[bespoke_atelier]</code></p>
			<?php if ( $page_url ) : ?>
				<p><a href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $page_url ); ?></a></p>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'ba_settings_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ba_replicate_api_key"><?php esc_html_e( 'Replicate API key', 'bespoke-atelier' ); ?></label></th>
						<td><input id="ba_replicate_api_key" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[replicate_api_key]" type="password" class="regular-text" value="<?php echo esc_attr( $settings['replicate_api_key'] ?? '' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ba_conversation_model"><?php esc_html_e( 'Conversation model', 'bespoke-atelier' ); ?></label></th>
						<td><input id="ba_conversation_model" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[conversation_model]" type="text" class="regular-text" value="<?php echo esc_attr( $settings['conversation_model'] ?? 'google/gemini-3.1-pro' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ba_image_model"><?php esc_html_e( 'Image model', 'bespoke-atelier' ); ?></label></th>
						<td><input id="ba_image_model" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[image_model]" type="text" class="regular-text" value="<?php echo esc_attr( $settings['image_model'] ?? 'google/nano-banana' ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="ba_product_id"><?php esc_html_e( 'WooCommerce product ID', 'bespoke-atelier' ); ?></label></th>
						<td>
							<input id="ba_product_id" name="<?php echo esc_attr( self::OPTION_KEY ); ?>[product_id]" type="number" class="small-text" value="<?php echo esc_attr( $settings['product_id'] ?? 0 ); ?>" min="0" />
							<p class="description"><?php esc_html_e( 'Used when the client selects a generated dress and continues to checkout. Leave as 0 to let the plugin create its own hidden product.', 'bespoke-atelier' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public function render_shortcode() {
		$this->enqueue_assets();

		return '<div id="ba-atelier-app" class="ba-atelier-app"></div>';
	}

	public function render_report_landing_shortcode( $atts = array() ) {
		$atts = shortcode_atts(
			array(
				'cta_url'   => '#',
				'cta_label' => 'Get This Report for $249',
			),
			$atts,
			'ba_report_landing'
		);

		$this->enqueue_report_landing_assets();

		ob_start();

		$cta_url   = esc_url( $atts['cta_url'] );
		$cta_label = sanitize_text_field( $atts['cta_label'] );

		require BA_PLUGIN_DIR . 'templates/report-landing-content.php';

		return ob_get_clean();
	}

	public function register_page_templates( $templates ) {
		$templates['ba-report-landing-template.php'] = __( 'Bespoke Report Landing', 'bespoke-atelier' );

		return $templates;
	}

	public function load_page_template( $template ) {
		if ( ! is_singular( 'page' ) ) {
			return $template;
		}

		$page_template = get_page_template_slug( get_queried_object_id() );

		if ( 'ba-report-landing-template.php' !== $page_template ) {
			return $template;
		}

		$plugin_template = BA_PLUGIN_DIR . 'templates/page-report-landing.php';

		return file_exists( $plugin_template ) ? $plugin_template : $template;
	}

	private function enqueue_assets() {
		wp_enqueue_style(
			'ba-frontend',
			BA_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			$this->get_asset_version( 'assets/css/frontend.css' )
		);

		wp_enqueue_script(
			'ba-frontend',
			BA_PLUGIN_URL . 'assets/js/frontend.js',
			array(),
			$this->get_asset_version( 'assets/js/frontend.js' ),
			true
		);

		wp_localize_script(
			'ba-frontend',
			'baAtelier',
			array(
				'restUrl'      => esc_url_raw( rest_url( 'ba/v1/' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'pageUrl'      => $this->get_atelier_page_url(),
				'checkoutUrl'  => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '',
				'tailoringMarkup' => $this->get_tailoring_markup(),
				'messages'     => array(
					'configMissing'        => __( 'Add your Replicate API key in the Bespoke Atelier settings page first.', 'bespoke-atelier' ),
					'uploading'            => __( 'Uploading inspiration...', 'bespoke-atelier' ),
					'generating'           => __( 'Sketching concepts...', 'bespoke-atelier' ),
					'redirectingTailoring' => __( 'Opening tailoring customizer...', 'bespoke-atelier' ),
					'addingToCart'         => __( 'Adding your tailored dress to cart...', 'bespoke-atelier' ),
				),
			)
		);
	}

	public function enqueue_product_tailoring_assets() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$product_id = get_queried_object_id();

		if ( ! $this->is_checkout_product( $product_id ) ) {
			return;
		}

		wp_enqueue_style(
			'ba-tailoring',
			BA_PLUGIN_URL . 'assets/css/tailoring.css',
			array(),
			$this->get_asset_version( 'assets/css/tailoring.css' )
		);

		wp_enqueue_script(
			'ba-tailoring',
			BA_PLUGIN_URL . 'assets/js/tailoring.js',
			array(),
			$this->get_asset_version( 'assets/js/tailoring.js' ),
			true
		);
	}

	private function enqueue_report_landing_assets() {
		wp_enqueue_style(
			'ba-report-landing',
			BA_PLUGIN_URL . 'assets/css/report-landing.css',
			array(),
			$this->get_asset_version( 'assets/css/report-landing.css' )
		);
	}

	public function register_rest_routes() {
		register_rest_route(
			'ba/v1',
			'/upload',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_upload' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'ba/v1',
			'/chat',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_chat' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'ba/v1',
			'/concepts',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_concepts' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'ba/v1',
			'/render',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_render' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'ba/v1',
			'/add-to-cart',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_add_to_cart' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public function handle_upload( WP_REST_Request $request ) {
		unset( $request );

		if ( empty( $_FILES['file'] ) ) {
			return new WP_Error( 'ba_no_file', __( 'No file uploaded.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$file = wp_handle_upload(
			$_FILES['file'],
			array(
				'test_form' => false,
				'mimes'     => array(
					'jpg|jpeg' => 'image/jpeg',
					'png'      => 'image/png',
					'webp'     => 'image/webp',
				),
			)
		);

		if ( ! empty( $file['error'] ) ) {
			return new WP_Error( 'ba_upload_failed', $file['error'], array( 'status' => 400 ) );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $file['type'],
				'post_title'     => sanitize_file_name( wp_basename( $file['file'] ) ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$file['file']
		);

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		$metadata = wp_generate_attachment_metadata( $attachment_id, $file['file'] );
		wp_update_attachment_metadata( $attachment_id, $metadata );

		return rest_ensure_response(
			array(
				'attachment_id' => $attachment_id,
				'url'           => wp_get_attachment_url( $attachment_id ),
			)
		);
	}

	public function handle_chat( WP_REST_Request $request ) {
		$client = new BA_Replicate_Client();

		if ( ! $client->is_configured() ) {
			return new WP_Error( 'ba_not_configured', __( 'Replicate is not configured.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$history       = $request->get_param( 'history' );
		$mode          = sanitize_key( $request->get_param( 'mode' ) );
		$attachment_id = absint( $request->get_param( 'attachment_id' ) );
		$image_urls    = $attachment_id ? array( wp_get_attachment_url( $attachment_id ) ) : array();

		if ( ! is_array( $history ) ) {
			$history = array();
		}

		$response = $client->create_stylist_reply( $mode, $history, array_filter( $image_urls ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return rest_ensure_response(
			array(
				'reply'              => sanitize_textarea_field( $response['reply'] ?? '' ),
				'suggestions'        => array_values( array_filter( array_map( 'sanitize_text_field', $response['suggestions'] ?? array() ) ) ),
				'ready_for_concepts' => ! empty( $response['ready_for_concepts'] ),
				'brief'              => sanitize_textarea_field( $response['brief'] ?? '' ),
			)
		);
	}

	public function handle_concepts( WP_REST_Request $request ) {
		$client = new BA_Replicate_Client();

		if ( ! $client->is_configured() ) {
			return new WP_Error( 'ba_not_configured', __( 'Replicate is not configured.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$mode          = sanitize_key( $request->get_param( 'mode' ) );
		$brief         = wp_kses_post( (string) $request->get_param( 'brief' ) );
		$history       = $request->get_param( 'history' );
		$attachment_id = absint( $request->get_param( 'attachment_id' ) );
		$image_urls    = $attachment_id ? array( wp_get_attachment_url( $attachment_id ) ) : array();

		if ( '' === trim( $brief ) && is_array( $history ) ) {
			$brief = $this->history_to_brief( $history );
		}

		if ( '' === trim( $brief ) ) {
			return new WP_Error( 'ba_missing_brief', __( 'A design brief is required before generating concepts.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$concepts_response = $client->generate_concepts( $mode, $brief, array_filter( $image_urls ) );

		if ( is_wp_error( $concepts_response ) ) {
			return $concepts_response;
		}

		$concepts = array();

		foreach ( array_slice( $concepts_response['concepts'] ?? array(), 0, 3 ) as $concept ) {
			$title        = sanitize_text_field( $concept['title'] ?? '' );
			$tagline      = sanitize_text_field( $concept['tagline'] ?? '' );
			$summary      = sanitize_textarea_field( $concept['summary'] ?? '' );
			$image_prompt = sanitize_textarea_field( $concept['image_prompt'] ?? '' );

			if ( '' === $image_prompt ) {
				continue;
			}

			$concepts[] = array(
				'title'        => $title,
				'tagline'      => $tagline,
				'summary'      => $summary,
				'image_prompt' => $image_prompt,
				'image_url'    => '',
				'error'        => '',
			);
		}

		return rest_ensure_response(
			array(
				'brief'    => $brief,
				'concepts' => $concepts,
			)
		);
	}

	public function handle_render( WP_REST_Request $request ) {
		$client = new BA_Replicate_Client();

		if ( ! $client->is_configured() ) {
			return new WP_Error( 'ba_not_configured', __( 'Replicate is not configured.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$prompt        = sanitize_textarea_field( (string) $request->get_param( 'image_prompt' ) );
		$attachment_id = absint( $request->get_param( 'attachment_id' ) );
		$image_urls    = $attachment_id ? array( wp_get_attachment_url( $attachment_id ) ) : array();

		if ( '' === trim( $prompt ) ) {
			return new WP_Error( 'ba_missing_prompt', __( 'An image prompt is required.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$image = $client->generate_image( $prompt, array_filter( $image_urls ) );

		if ( is_wp_error( $image ) ) {
			return rest_ensure_response(
				array(
					'image_url' => '',
					'error'     => $image->get_error_message(),
				)
			);
		}

		return rest_ensure_response(
			array(
				'image_url'     => $image['url'],
				'attachment_id' => $image['attachment_id'],
				'error'         => '',
			)
		);
	}

	public function handle_add_to_cart( WP_REST_Request $request ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'ba_woocommerce_missing', __( 'WooCommerce is required for checkout.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$product_id = $this->get_checkout_product_id();

		if ( ! $product_id ) {
			return new WP_Error( 'ba_product_missing', __( 'No WooCommerce product is configured for the atelier checkout flow.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$concept = $request->get_param( 'concept' );
		$brief   = sanitize_textarea_field( (string) $request->get_param( 'brief' ) );
		$mode    = sanitize_key( $request->get_param( 'mode' ) );
		$measurements = $request->get_param( 'measurements' );
		$customization_note = sanitize_textarea_field( (string) $request->get_param( 'customization_note' ) );
		$customization_photo = esc_url_raw( (string) $request->get_param( 'customization_photo' ) );

		if ( ! is_array( $concept ) ) {
			return new WP_Error( 'ba_invalid_concept', __( 'A selected design is required.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$title = sanitize_text_field( $concept['title'] ?? '' );
		$image = esc_url_raw( $concept['image_url'] ?? '' );

		if ( '' === $title || '' === $image ) {
			return new WP_Error( 'ba_invalid_selection', __( 'Select a generated dress image before continuing to checkout.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		$measurements = $this->sanitize_measurements_payload( $measurements );

		if ( empty( $measurements ) ) {
			return new WP_Error( 'ba_missing_measurements', __( 'Add tailoring measurements before continuing to checkout.', 'bespoke-atelier' ), array( 'status' => 400 ) );
		}

		foreach ( $this->get_required_tailoring_field_keys() as $key ) {
			if ( empty( $measurements[ $key ] ) || ! is_numeric( $measurements[ $key ] ) || floatval( $measurements[ $key ] ) <= 0 ) {
				$fields = $this->get_default_tailoring_fields();
				$label  = $fields[ $key ]['label'] ?? $key;
				return new WP_Error(
					'ba_invalid_measurements',
					sprintf(
						/* translators: %s: measurement label */
						__( '%s is required.', 'bespoke-atelier' ),
						$label
					),
					array( 'status' => 400 )
				);
			}
		}

		$this->ensure_woocommerce_cart();

		if ( ! WC()->cart ) {
			return new WP_Error( 'ba_cart_unavailable', __( 'WooCommerce cart could not be initialized.', 'bespoke-atelier' ), array( 'status' => 500 ) );
		}

		$atelier = array(
			'mode'         => $mode,
			'brief'        => $brief,
			'title'        => $title,
			'tagline'      => sanitize_text_field( $concept['tagline'] ?? '' ),
			'summary'      => sanitize_textarea_field( $concept['summary'] ?? '' ),
			'image_url'    => $image,
			'image_prompt' => sanitize_textarea_field( $concept['image_prompt'] ?? '' ),
			'unique_key'   => wp_generate_uuid4(),
		);

		$cart_item_data = array(
			'ba_atelier'               => $atelier,
			'ba_tailoring_measurements' => $measurements,
		);

		if ( '' !== $customization_note ) {
			$cart_item_data['ba_customization_note'] = $customization_note;
		}

		if ( '' !== $customization_photo ) {
			$cart_item_data['ba_customization_photo'] = $customization_photo;
		}

		$added_key = WC()->cart->add_to_cart( $product_id, 1, 0, array(), $cart_item_data );

		if ( ! $added_key ) {
			return new WP_Error( 'ba_add_to_cart_failed', __( 'Unable to add the tailored design to cart.', 'bespoke-atelier' ), array( 'status' => 500 ) );
		}

		return rest_ensure_response(
			array(
				'cart_item_key' => $added_key,
				'product_id'   => $product_id,
				'checkout_url' => wc_get_checkout_url(),
				'cart_url'     => wc_get_cart_url(),
			)
		);
	}

	public function render_tailoring_selection_summary() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		global $product;

		if ( ! $product instanceof WC_Product || ! $this->is_checkout_product( $product->get_id() ) ) {
			return;
		}

		$atelier = $this->get_pending_atelier_selection();

		if ( empty( $atelier ) ) {
			return;
		}

		$title   = sanitize_text_field( $atelier['title'] ?? '' );
		$tagline = sanitize_text_field( $atelier['tagline'] ?? '' );
		$brief   = sanitize_textarea_field( $atelier['brief'] ?? '' );
		$image   = esc_url( $atelier['image_url'] ?? '' );

		?>
		<div class="ba-tailoring-selection" style="margin:0 0 24px;padding:20px;border:1px solid rgba(212,186,148,0.25);background:#17120e;color:#f4ede4;">
			<p style="margin:0 0 8px;font-size:12px;letter-spacing:.18em;text-transform:uppercase;color:#cabba9;"><?php esc_html_e( 'Selected Atelier Design', 'bespoke-atelier' ); ?></p>
			<div style="display:flex;gap:18px;align-items:flex-start;flex-wrap:wrap;">
				<?php if ( $image ) : ?>
					<img src="<?php echo $image; ?>" alt="<?php echo esc_attr( $title ); ?>" style="display:block;width:160px;max-width:100%;aspect-ratio:4/5;object-fit:cover;border:1px solid rgba(212,186,148,0.2);" />
				<?php endif; ?>
				<div style="flex:1;min-width:240px;">
					<?php if ( $tagline ) : ?>
						<p style="margin:0 0 8px;font-size:12px;letter-spacing:.16em;text-transform:uppercase;color:#d8a46b;"><?php echo esc_html( $tagline ); ?></p>
					<?php endif; ?>
					<?php if ( $title ) : ?>
						<h3 style="margin:0 0 12px;font-size:32px;line-height:1.05;color:#f4ede4;"><?php echo esc_html( $title ); ?></h3>
					<?php endif; ?>
					<?php if ( $brief ) : ?>
						<p style="margin:0;color:#cabba9;line-height:1.7;"><?php echo esc_html( $brief ); ?></p>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	public function render_tailoring_hidden_fields() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		global $product;

		if ( ! $product instanceof WC_Product || ! $this->is_checkout_product( $product->get_id() ) ) {
			return;
		}

		$atelier = $this->get_pending_atelier_selection();

		if ( empty( $atelier ) ) {
			return;
		}

		foreach ( array(
			'mode',
			'brief',
			'title',
			'tagline',
			'summary',
			'image_url',
			'image_prompt',
			'unique_key',
		) as $key ) {
			if ( empty( $atelier[ $key ] ) ) {
				continue;
			}

			printf(
				'<input type="hidden" name="ba_atelier[%1$s]" value="%2$s" />',
				esc_attr( $key ),
				esc_attr( $atelier[ $key ] )
			);
		}
	}

	public function render_tailoring_form() {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		global $product;

		if ( ! $product instanceof WC_Product || ! $this->is_checkout_product( $product->get_id() ) ) {
			return;
		}

		$fields          = $this->get_default_tailoring_fields();
		$required_fields = $this->get_required_tailoring_field_keys();
		$posted          = $this->get_posted_tailoring_measurements();
		$note            = isset( $_POST['ba_customization_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ba_customization_note'] ) ) : '';
		?>
		<section class="ba-tailoring" data-ba-tailoring>
			<div class="ba-tailoring__intro">
				<p class="ba-tailoring__eyebrow"><?php esc_html_e( 'Tailoring Customizer', 'bespoke-atelier' ); ?></p>
				<h3><?php esc_html_e( 'Enter measurements for this selected dress', 'bespoke-atelier' ); ?></h3>
				<p><?php esc_html_e( 'This tailoring step is built directly into Bespoke Atelier. Complete the required measurements before adding the design to cart.', 'bespoke-atelier' ); ?></p>
			</div>
			<div class="ba-tailoring__grid">
				<div class="ba-tailoring__column">
					<h4><?php esc_html_e( 'Front Measurements', 'bespoke-atelier' ); ?></h4>
					<?php foreach ( $fields as $key => $field ) : ?>
						<?php if ( 'front' !== $field['side'] ) { continue; } ?>
						<?php $this->render_tailoring_field( $key, $field, $required_fields, $posted ); ?>
					<?php endforeach; ?>
				</div>
				<div class="ba-tailoring__column">
					<h4><?php esc_html_e( 'Back Measurements', 'bespoke-atelier' ); ?></h4>
					<?php foreach ( $fields as $key => $field ) : ?>
						<?php if ( 'back' !== $field['side'] ) { continue; } ?>
						<?php $this->render_tailoring_field( $key, $field, $required_fields, $posted ); ?>
					<?php endforeach; ?>
				</div>
			</div>
			<div class="ba-tailoring__extras">
				<div class="ba-tailoring__field">
					<label for="ba_customization_note"><?php esc_html_e( 'Special Customization Note', 'bespoke-atelier' ); ?></label>
					<textarea id="ba_customization_note" name="ba_customization_note" rows="4" placeholder="<?php esc_attr_e( 'Share fit notes, neckline changes, sleeve ideas, or any finishing requests.', 'bespoke-atelier' ); ?>"><?php echo esc_textarea( $note ); ?></textarea>
				</div>
				<div class="ba-tailoring__field">
					<label for="ba_customization_photo"><?php esc_html_e( 'Attach Your Photo', 'bespoke-atelier' ); ?></label>
					<input id="ba_customization_photo" name="ba_customization_photo" type="file" accept="image/*" />
					<p class="ba-tailoring__hint"><?php esc_html_e( 'Optional. Upload a reference body photo or a detail you want preserved.', 'bespoke-atelier' ); ?></p>
				</div>
			</div>
		</section>
		<?php
	}

	public function validate_atelier_selection( $passed, $product_id, $qty ) {
		unset( $qty );

		if ( ! $this->is_checkout_product( $product_id ) ) {
			return $passed;
		}

		$atelier = $this->get_posted_atelier_selection();

		if ( empty( $atelier ) ) {
			$atelier = $this->get_pending_atelier_selection();
		}

		if ( empty( $atelier['title'] ) || empty( $atelier['image_url'] ) ) {
			wc_add_notice( __( 'Select a generated atelier dress before continuing to tailoring.', 'bespoke-atelier' ), 'error' );
			return false;
		}

		return $passed;
	}

	public function validate_tailoring_fields( $passed, $product_id, $qty ) {
		unset( $qty );

		if ( ! $this->is_checkout_product( $product_id ) ) {
			return $passed;
		}

		$measurements = $this->get_posted_tailoring_measurements();

		if ( empty( $measurements ) ) {
			wc_add_notice( __( 'Please enter your tailoring measurements.', 'bespoke-atelier' ), 'error' );
			return false;
		}

		foreach ( $this->get_required_tailoring_field_keys() as $key ) {
			$value = $measurements[ $key ] ?? '';

			if ( '' === $value || ! is_numeric( $value ) || floatval( $value ) <= 0 ) {
				$label = $this->get_default_tailoring_fields()[ $key ]['label'] ?? $key;
				wc_add_notice(
					sprintf(
						/* translators: %s: measurement label */
						__( '%s is required.', 'bespoke-atelier' ),
						esc_html( $label )
					),
					'error'
				);
				return false;
			}
		}

		return $passed;
	}

	public function capture_atelier_cart_item_data( $cart_item_data, $product_id ) {
		if ( ! $this->is_checkout_product( $product_id ) ) {
			return $cart_item_data;
		}

		$atelier = $this->get_posted_atelier_selection();

		if ( empty( $atelier ) ) {
			$atelier = $this->get_pending_atelier_selection();
		}

		if ( empty( $atelier['title'] ) || empty( $atelier['image_url'] ) ) {
			return $cart_item_data;
		}

		if ( empty( $atelier['unique_key'] ) ) {
			$atelier['unique_key'] = wp_generate_uuid4();
		}

		$cart_item_data['ba_atelier'] = $atelier;
		$this->clear_pending_atelier_selection();

		return $cart_item_data;
	}

	public function capture_tailoring_cart_item_data( $cart_item_data, $product_id ) {
		if ( ! $this->is_checkout_product( $product_id ) ) {
			return $cart_item_data;
		}

		$measurements = $this->get_posted_tailoring_measurements();

		if ( ! empty( $measurements ) ) {
			$cart_item_data['ba_tailoring_measurements'] = $measurements;
		}

		if ( ! empty( $_POST['ba_customization_note'] ) ) {
			$cart_item_data['ba_customization_note'] = sanitize_textarea_field( wp_unslash( $_POST['ba_customization_note'] ) );
		}

		if ( isset( $_FILES['ba_customization_photo'] ) && ! empty( $_FILES['ba_customization_photo']['tmp_name'] ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';

			$uploaded_file = wp_handle_upload(
				$_FILES['ba_customization_photo'],
				array(
					'test_form' => false,
				)
			);

			if ( ! empty( $uploaded_file['url'] ) ) {
				$cart_item_data['ba_customization_photo'] = esc_url_raw( $uploaded_file['url'] );
			} elseif ( ! empty( $uploaded_file['error'] ) ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: upload error */
						__( 'Customization photo upload failed: %s', 'bespoke-atelier' ),
						esc_html( $uploaded_file['error'] )
					),
					'error'
				);
			}
		}

		return $cart_item_data;
	}

	private function history_to_brief( $history ) {
		$lines = array();

		foreach ( $history as $item ) {
			if ( empty( $item['role'] ) || empty( $item['content'] ) ) {
				continue;
			}

			if ( 'user' !== $item['role'] ) {
				continue;
			}

			$lines[] = sanitize_text_field( $item['content'] );
		}

		return implode( "\n", array_slice( $lines, -6 ) );
	}

	private function get_atelier_page_url() {
		$page = get_page_by_path( self::PAGE_SLUG );

		return $page ? get_permalink( $page ) : '';
	}

	private function get_asset_version( $relative_path ) {
		$absolute_path = BA_PLUGIN_DIR . ltrim( $relative_path, '/\\' );

		if ( file_exists( $absolute_path ) ) {
			return (string) filemtime( $absolute_path );
		}

		return BA_PLUGIN_VERSION;
	}

	private function get_tailoring_markup() {
		$tailoring_fields = $this->get_default_tailoring_fields();

		ob_start();
		require BA_PLUGIN_DIR . 'templates/tailoring-stage.php';
		return ob_get_clean();
	}

	private function maybe_migrate_settings() {
		$settings = get_option( self::OPTION_KEY, array() );

		if ( empty( $settings ) || ! is_array( $settings ) ) {
			return;
		}

		$updated = false;

		if (
			empty( $settings['image_model'] ) ||
			'google/gemini-2.5-flash-image' === $settings['image_model'] ||
			$this->looks_like_token( $settings['image_model'] ) ||
			(
				! empty( $settings['replicate_api_key'] ) &&
				$settings['image_model'] === $settings['replicate_api_key']
			)
		) {
			$settings['image_model'] = 'google/nano-banana';
			$updated                 = true;
		}

		if (
			empty( $settings['conversation_model'] ) ||
			'google/gemini-2.5-flash' === $settings['conversation_model'] ||
			$this->looks_like_token( $settings['conversation_model'] ) ||
			(
				! empty( $settings['replicate_api_key'] ) &&
				$settings['conversation_model'] === $settings['replicate_api_key']
			)
		) {
			$settings['conversation_model'] = 'google/gemini-3.1-pro';
			$updated                        = true;
		}

		if ( empty( $settings['product_id'] ) ) {
			$settings['product_id'] = $this->maybe_create_checkout_product();
			$updated                = true;
		}

		if ( $updated ) {
			update_option( self::OPTION_KEY, $settings );
		}
	}

	private function maybe_create_checkout_product() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return 0;
		}

		$existing = get_page_by_title( 'Bespoke Atelier Design Selection', OBJECT, 'product' );

		if ( $existing instanceof WP_Post ) {
			$this->ensure_tailoring_ready_product( (int) $existing->ID );
			return (int) $existing->ID;
		}

		$product_id = wp_insert_post(
			array(
				'post_title'   => 'Bespoke Atelier Design Selection',
				'post_content' => 'Client-selected bespoke atelier design.',
				'post_status'  => 'publish',
				'post_type'    => 'product',
			)
		);

		if ( is_wp_error( $product_id ) || ! $product_id ) {
			return 0;
		}

		update_post_meta( $product_id, '_regular_price', '0' );
		update_post_meta( $product_id, '_price', '0' );
		update_post_meta( $product_id, '_virtual', 'yes' );
		update_post_meta( $product_id, '_sold_individually', 'yes' );
		update_post_meta( $product_id, '_manage_stock', 'no' );
		update_post_meta( $product_id, '_visibility', 'hidden' );
		wp_set_object_terms( $product_id, 'simple', 'product_type' );

		if ( taxonomy_exists( 'product_visibility' ) ) {
			wp_set_object_terms( $product_id, array( 'exclude-from-catalog', 'exclude-from-search' ), 'product_visibility', false );
		}

		$this->ensure_tailoring_ready_product( (int) $product_id );

		return (int) $product_id;
	}

	private function get_checkout_product_id() {
		$settings   = get_option( self::OPTION_KEY, array() );
		$product_id = absint( $settings['product_id'] ?? 0 );

		if ( $product_id && 'product' === get_post_type( $product_id ) ) {
			$this->ensure_tailoring_ready_product( $product_id );
			return $product_id;
		}

		$product_id = $this->maybe_create_checkout_product();

		if ( $product_id ) {
			$settings['product_id'] = $product_id;
			update_option( self::OPTION_KEY, $settings );
		}

		return $product_id;
	}

	private function ensure_woocommerce_cart() {
		if ( ! function_exists( 'WC' ) ) {
			return;
		}

		if ( null === WC()->session ) {
			$session_class = apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' );
			WC()->session  = new $session_class();
			WC()->session->init();
		}

		if ( null === WC()->customer ) {
			WC()->customer = new WC_Customer( get_current_user_id(), true );
		}

		if ( null === WC()->cart ) {
			WC()->cart = new WC_Cart();
		}

		WC()->cart->get_cart();
	}

	private function is_checkout_product( $product_id ) {
		return $product_id && $product_id === $this->get_checkout_product_id();
	}

	private function set_pending_atelier_selection( $atelier ) {
		$this->ensure_woocommerce_cart();

		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, $atelier );
		}
	}

	private function get_pending_atelier_selection() {
		$this->ensure_woocommerce_cart();

		if ( ! WC()->session ) {
			return array();
		}

		$atelier = WC()->session->get( self::SESSION_KEY );

		return is_array( $atelier ) ? $atelier : array();
	}

	private function clear_pending_atelier_selection() {
		$this->ensure_woocommerce_cart();

		if ( WC()->session ) {
			WC()->session->__unset( self::SESSION_KEY );
		}
	}

	private function get_posted_atelier_selection() {
		if ( empty( $_POST['ba_atelier'] ) || ! is_array( $_POST['ba_atelier'] ) ) {
			return array();
		}

		$atelier = wp_unslash( $_POST['ba_atelier'] );

		return array(
			'mode'         => sanitize_key( $atelier['mode'] ?? '' ),
			'brief'        => sanitize_textarea_field( $atelier['brief'] ?? '' ),
			'title'        => sanitize_text_field( $atelier['title'] ?? '' ),
			'tagline'      => sanitize_text_field( $atelier['tagline'] ?? '' ),
			'summary'      => sanitize_textarea_field( $atelier['summary'] ?? '' ),
			'image_url'    => esc_url_raw( $atelier['image_url'] ?? '' ),
			'image_prompt' => sanitize_textarea_field( $atelier['image_prompt'] ?? '' ),
			'unique_key'   => sanitize_text_field( $atelier['unique_key'] ?? '' ),
		);
	}

	private function ensure_tailoring_ready_product( $product_id ) {
		if ( ! $product_id ) {
			return;
		}

		$settings = get_post_meta( $product_id, '_wctc_product_settings', true );
		$settings = is_array( $settings ) ? $settings : array();

		if ( ! empty( $settings['enabled'] ) ) {
			$settings['enabled'] = false;
			update_post_meta( $product_id, '_wctc_product_settings', $settings );
		}
	}

	private function get_default_tailoring_fields() {
		return array(
			'head_circumference'    => array( 'label' => 'Head Circumference', 'enabled' => true, 'required' => false, 'side' => 'front' ),
			'neck_girth'          => array( 'label' => 'Neck Girth', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'upper_bust'          => array( 'label' => 'Upper Bust', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'medium_bust'         => array( 'label' => 'Medium Bust', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'lower_bust'          => array( 'label' => 'Lower Bust', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'waist'               => array( 'label' => 'Waist', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'height'              => array( 'label' => 'Height', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'waist_to_floor'      => array( 'label' => 'Waist to Floor', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'waist_to_knee'       => array( 'label' => 'Waist to Knee', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'front_corset_height' => array( 'label' => 'Front Corset Height', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'bust_height'         => array( 'label' => 'Bust Height', 'enabled' => true, 'required' => true, 'side' => 'front' ),
			'shoulder_span'       => array( 'label' => 'Shoulder Span', 'enabled' => true, 'required' => true, 'side' => 'back' ),
			'hips'                => array( 'label' => 'Hips', 'enabled' => true, 'required' => true, 'side' => 'back' ),
			'corset_back_height'  => array( 'label' => 'Corset Back Height', 'enabled' => true, 'required' => false, 'side' => 'back' ),
			'corset_side'         => array( 'label' => 'Corset Side', 'enabled' => true, 'required' => false, 'side' => 'back' ),
			'arm_girth'           => array( 'label' => 'Arm Girth', 'enabled' => true, 'required' => false, 'side' => 'back' ),
			'sleeve_length'       => array( 'label' => 'Sleeve Length', 'enabled' => true, 'required' => false, 'side' => 'back' ),
			'wrist_girth'         => array( 'label' => 'Wrist Girth', 'enabled' => true, 'required' => false, 'side' => 'back' ),
		);
	}

	private function get_required_tailoring_field_keys() {
		return array(
			'neck_girth',
			'upper_bust',
			'medium_bust',
			'lower_bust',
			'waist',
			'height',
			'waist_to_floor',
		);
	}

	private function get_posted_tailoring_measurements() {
		if ( empty( $_POST['ba_measurements'] ) || ! is_array( $_POST['ba_measurements'] ) ) {
			return array();
		}

		$measurements = array();

		foreach ( wp_unslash( $_POST['ba_measurements'] ) as $key => $value ) {
			$key = sanitize_key( $key );

			if ( '' === trim( (string) $value ) ) {
				continue;
			}

			$measurements[ $key ] = wc_format_decimal( $value );
		}

		return $measurements;
	}

	private function sanitize_measurements_payload( $measurements ) {
		if ( ! is_array( $measurements ) ) {
			return array();
		}

		$clean = array();

		foreach ( $measurements as $key => $value ) {
			$key = sanitize_key( $key );

			if ( '' === trim( (string) $value ) ) {
				continue;
			}

			$clean[ $key ] = wc_format_decimal( $value );
		}

		return $clean;
	}

	private function render_tailoring_field( $key, $field, $required_fields, $posted ) {
		$value       = isset( $posted[ $key ] ) ? $posted[ $key ] : '';
		$is_required = in_array( $key, $required_fields, true );

		printf(
			'<div class="ba-tailoring__field">
				<label for="ba-measurement-%1$s">%2$s%3$s</label>
				<div class="ba-tailoring__input-wrap">
					<input id="ba-measurement-%1$s" name="ba_measurements[%1$s]" type="number" min="0" step="0.1" value="%4$s" %5$s />
					<span>in</span>
				</div>
			</div>',
			esc_attr( $key ),
			esc_html( $field['label'] ),
			$is_required ? ' *' : '',
			esc_attr( $value ),
			$is_required ? 'required' : ''
		);
	}

	public function render_cart_item_data( $item_data, $cart_item ) {
		if ( empty( $cart_item['ba_atelier'] ) || ! is_array( $cart_item['ba_atelier'] ) ) {
			return $item_data;
		}

		$atelier = $cart_item['ba_atelier'];

		if ( ! empty( $atelier['title'] ) ) {
			$item_data[] = array(
				'key'   => __( 'Selected Design', 'bespoke-atelier' ),
				'value' => sanitize_text_field( $atelier['title'] ),
			);
		}

		if ( ! empty( $atelier['tagline'] ) ) {
			$item_data[] = array(
				'key'   => __( 'Direction', 'bespoke-atelier' ),
				'value' => sanitize_text_field( $atelier['tagline'] ),
			);
		}

		if ( ! empty( $atelier['brief'] ) ) {
			$item_data[] = array(
				'key'   => __( 'Atelier Brief', 'bespoke-atelier' ),
				'value' => sanitize_textarea_field( $atelier['brief'] ),
			);
		}

		if ( ! empty( $cart_item['ba_tailoring_measurements'] ) && is_array( $cart_item['ba_tailoring_measurements'] ) ) {
			foreach ( $cart_item['ba_tailoring_measurements'] as $key => $value ) {
				$label = $this->get_default_tailoring_fields()[ $key ]['label'] ?? ucwords( str_replace( '_', ' ', $key ) );
				$item_data[] = array(
					'key'   => $label,
					'value' => sanitize_text_field( $value . ' in' ),
				);
			}
		}

		if ( ! empty( $cart_item['ba_customization_note'] ) ) {
			$item_data[] = array(
				'key'   => __( 'Customization Note', 'bespoke-atelier' ),
				'value' => sanitize_textarea_field( $cart_item['ba_customization_note'] ),
			);
		}

		if ( ! empty( $cart_item['ba_customization_photo'] ) ) {
			$item_data[] = array(
				'key'   => __( 'Customization Photo', 'bespoke-atelier' ),
				'value' => sprintf(
					'<a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
					esc_url( $cart_item['ba_customization_photo'] ),
					esc_html__( 'View uploaded file', 'bespoke-atelier' )
				),
			);
		}

		return $item_data;
	}

	public function add_order_item_meta( $item, $cart_item_key, $values, $order ) {
		unset( $cart_item_key, $order );

		if ( empty( $values['ba_atelier'] ) || ! is_array( $values['ba_atelier'] ) ) {
			return;
		}

		$atelier = $values['ba_atelier'];

		foreach ( array(
			'Selected Design' => 'title',
			'Direction'       => 'tagline',
			'Atelier Brief'   => 'brief',
			'Summary'         => 'summary',
			'Mode'            => 'mode',
			'Image URL'       => 'image_url',
		) as $label => $key ) {
			if ( ! empty( $atelier[ $key ] ) ) {
				$item->add_meta_data( $label, $atelier[ $key ], true );
			}
		}

		if ( ! empty( $values['ba_tailoring_measurements'] ) && is_array( $values['ba_tailoring_measurements'] ) ) {
			foreach ( $values['ba_tailoring_measurements'] as $key => $value ) {
				$label = $this->get_default_tailoring_fields()[ $key ]['label'] ?? ucwords( str_replace( '_', ' ', $key ) );
				$item->add_meta_data( $label, $value . ' in', true );
			}
		}

		if ( ! empty( $values['ba_customization_note'] ) ) {
			$item->add_meta_data( __( 'Customization Note', 'bespoke-atelier' ), $values['ba_customization_note'], true );
		}

		if ( ! empty( $values['ba_customization_photo'] ) ) {
			$item->add_meta_data( __( 'Customization Photo', 'bespoke-atelier' ), $values['ba_customization_photo'], true );
		}
	}

	private function looks_like_token( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return false;
		}

		return 1 === preg_match( '#^(r8_|r1_)?[A-Za-z0-9]{24,}$#', $value );
	}
}
