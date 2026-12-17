<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BA_Replicate_Client {
	const OPTION_KEY = 'ba_settings';

	private $api_key = '';
	private $conversation_model = 'google/gemini-3.1-pro';
	private $image_model = 'google/nano-banana';

	public function __construct() {
		$settings = get_option( self::OPTION_KEY, array() );

		$this->api_key            = isset( $settings['replicate_api_key'] ) ? trim( (string) $settings['replicate_api_key'] ) : '';
		$this->conversation_model = ! empty( $settings['conversation_model'] ) ? trim( (string) $settings['conversation_model'] ) : $this->conversation_model;
		$this->image_model        = ! empty( $settings['image_model'] ) ? trim( (string) $settings['image_model'] ) : $this->image_model;
	}

	public function is_configured() {
		return '' !== $this->api_key;
	}

	public function create_stylist_reply( $mode, $history, $image_urls = array() ) {
		$system_instruction  = "You are an elite bridal couture stylist named Celeste.\n";
		$system_instruction .= "Respond in valid JSON only with this shape:\n";
		$system_instruction .= '{"reply":"","suggestions":["","",""],"ready_for_concepts":false,"brief":""}' . "\n";
		$system_instruction .= "Rules:\n";
		$system_instruction .= "- Ask one question at a time.\n";
		$system_instruction .= "- Be elegant, warm, concise, and design-focused.\n";
		$system_instruction .= "- Keep suggestions short and clickable.\n";
		$system_instruction .= "- Set ready_for_concepts to true only when you have enough detail to sketch three gown concepts.\n";
		$system_instruction .= "- The brief must be 2-4 sentences summarizing the desired gown direction.\n";
		$system_instruction .= "- Do not mention JSON or formatting.\n";
		$system_instruction .= "- If the mode is reference or sketch and an image is provided, treat it as inspiration, not something to copy.\n";
		$system_instruction .= "- Before you are ready for concepts, make sure you have asked whether the bride wants a veil, tiara, flower crown, fascinator, hair vine, or comb, and factor that into styling guidance.\n";
		$system_instruction .= "- If head accessories are mentioned, include that direction in the brief.\n";

		$prompt  = 'Mode: ' . $mode . "\n";
		$prompt .= "Conversation so far:\n" . wp_json_encode( $history, JSON_UNESCAPED_SLASHES ) . "\n";

		if ( ! empty( $image_urls ) ) {
			$prompt .= "An inspiration image is attached. Use it as visual context.\n";
		}

		return $this->request_json(
			$this->conversation_model,
			$this->build_conversation_input( $prompt, $system_instruction, $image_urls )
		);
	}

	public function generate_concepts( $mode, $brief, $image_urls = array() ) {
		$system_instruction  = "You are an elite couture design director.\n";
		$system_instruction .= "Return valid JSON only with this shape:\n";
		$system_instruction .= '{"concepts":[{"title":"","tagline":"","summary":"","image_prompt":""},{"title":"","tagline":"","summary":"","image_prompt":""},{"title":"","tagline":"","summary":"","image_prompt":""}]}' . "\n";
		$system_instruction .= "Rules:\n";
		$system_instruction .= "- Create exactly three distinct bridal gown concepts.\n";
		$system_instruction .= "- Each concept should feel editorial and premium.\n";
		$system_instruction .= "- image_prompt must be a complete prompt for an image model and should describe a full-length bridal fashion rendering.\n";
		$system_instruction .= "- Mention silhouette, fabric, embellishment, mood, lighting, and background styling.\n";
		$system_instruction .= "- If an inspiration image is attached, reinterpret rather than copy it.\n";

		$prompt  = 'Mode: ' . $mode . "\n";
		$prompt .= 'Brief: ' . $brief;

		return $this->request_json(
			$this->conversation_model,
			$this->build_conversation_input( $prompt, $system_instruction, $image_urls )
		);
	}

	public function generate_image( $prompt, $image_urls = array() ) {
		$input = array(
			'prompt'        => $prompt,
			'output_format' => 'jpg',
		);

		if ( ! empty( $image_urls ) ) {
			$input['image_input']  = array_values( $image_urls );
			$input['aspect_ratio'] = 'match_input_image';
		} else {
			$input['aspect_ratio'] = '4:5';
		}

		$body = $this->request_prediction( $this->image_model, $input, 60 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		if ( empty( $body['output'] ) ) {
			return new WP_Error( 'ba_missing_image', __( 'Replicate did not return an image.', 'bespoke-atelier' ) );
		}

		$output = $body['output'];
		$url    = is_array( $output ) ? reset( $output ) : $output;

		if ( ! is_string( $url ) || '' === $url ) {
			return new WP_Error( 'ba_invalid_image', __( 'Replicate returned an invalid image response.', 'bespoke-atelier' ) );
		}

		return $this->save_remote_file( $url, 'bespoke-atelier-render.jpg' );
	}

	private function request_json( $model, $input ) {
		$body = $this->request_prediction( $model, $input, 60 );

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$output = $this->normalize_text_output( isset( $body['output'] ) ? $body['output'] : '' );
		$json   = $this->extract_json( $output );

		if ( null === $json ) {
			return new WP_Error( 'ba_invalid_json', __( 'Replicate returned an unreadable JSON response.', 'bespoke-atelier' ) );
		}

		return $json;
	}

	private function build_conversation_input( $prompt, $system_instruction, $image_urls ) {
		$input = array(
			'prompt'             => $prompt,
			'system_instruction' => $system_instruction,
			'thinking_level'     => 'medium',
			'temperature'        => 0.7,
			'top_p'              => 0.95,
			'max_output_tokens'  => 4096,
		);

		if ( ! empty( $image_urls ) ) {
			$input['images'] = array_values( $image_urls );
		}

		return $input;
	}

	private function request_prediction( $model, $input, $wait_seconds ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'ba_missing_api_key', __( 'Replicate API key is not configured.', 'bespoke-atelier' ) );
		}

		$url = $this->build_prediction_url( $model );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$attempts = 0;
		$max_attempts = 3;

		do {
			$response = wp_remote_post(
				$url,
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $this->api_key,
						'Content-Type'  => 'application/json',
						'Prefer'        => 'wait=' . max( 1, min( 60, (int) $wait_seconds ) ),
					),
					'body'    => wp_json_encode(
						array(
							'input' => $input,
						)
					),
					'timeout' => 90,
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( 429 !== $code ) {
				break;
			}

			$attempts++;

			if ( $attempts >= $max_attempts ) {
				break;
			}

			$delay = $this->get_retry_delay_seconds( $response, $body );
			sleep( $delay );
		} while ( $attempts < $max_attempts );

		if ( $code >= 400 ) {
			$message = isset( $body['detail'] ) ? $body['detail'] : __( 'Replicate request failed.', 'bespoke-atelier' );
			return new WP_Error( 'ba_replicate_http', $message, array( 'status' => $code, 'body' => $body ) );
		}

		if ( ! is_array( $body ) ) {
			return new WP_Error( 'ba_replicate_empty', __( 'Replicate returned an empty response.', 'bespoke-atelier' ) );
		}

		if ( isset( $body['status'] ) && in_array( $body['status'], array( 'starting', 'processing' ), true ) && ! empty( $body['urls']['get'] ) ) {
			$body = $this->poll_prediction( $body['urls']['get'] );

			if ( is_wp_error( $body ) ) {
				return $body;
			}
		}

		if ( ! empty( $body['error'] ) ) {
			return new WP_Error( 'ba_replicate_error', is_array( $body['error'] ) ? wp_json_encode( $body['error'] ) : $body['error'] );
		}

		if ( isset( $body['status'] ) && 'failed' === $body['status'] ) {
			return new WP_Error( 'ba_replicate_failed', ! empty( $body['error'] ) ? $body['error'] : __( 'Prediction failed.', 'bespoke-atelier' ) );
		}

		return $body;
	}

	private function get_retry_delay_seconds( $response, $body ) {
		$headers = wp_remote_retrieve_headers( $response );

		if ( isset( $headers['retry-after'] ) ) {
			$retry_after = (int) $headers['retry-after'];
			if ( $retry_after > 0 ) {
				return min( 30, $retry_after );
			}
		}

		if ( is_array( $body ) && ! empty( $body['detail'] ) && preg_match( '/~(\d+)s/i', (string) $body['detail'], $matches ) ) {
			return min( 30, max( 2, (int) $matches[1] + 1 ) );
		}

		return 12;
	}

	private function build_prediction_url( $model ) {
		$model = trim( (string) $model );

		if ( '' === $model ) {
			return new WP_Error( 'ba_invalid_model', __( 'Replicate model cannot be empty.', 'bespoke-atelier' ) );
		}

		if ( 0 === strpos( $model, 'https://api.replicate.com/v1/models/' ) ) {
			return preg_replace( '#/+$#', '', $model );
		}

		if ( preg_match( '#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+):([A-Za-z0-9]+)$#', $model, $matches ) ) {
			return sprintf(
				'https://api.replicate.com/v1/models/%1$s/%2$s/versions/%3$s/predictions',
				rawurlencode( $matches[1] ),
				rawurlencode( $matches[2] ),
				rawurlencode( $matches[3] )
			);
		}

		if ( preg_match( '#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)$#', $model, $matches ) ) {
			return sprintf(
				'https://api.replicate.com/v1/models/%1$s/%2$s/predictions',
				rawurlencode( $matches[1] ),
				rawurlencode( $matches[2] )
			);
		}

		if ( preg_match( '#^[A-Za-z0-9]{24,}$#', $model ) && false === strpos( $model, '/' ) ) {
			return new WP_Error(
				'ba_invalid_model',
				sprintf(
					/* translators: %s: invalid model reference */
					__( 'Invalid Replicate model reference: %s. This looks like a token or key, not a model slug. Put your API token in the Replicate API key field, and use a model like google/nano-banana or google/gemini-2.5-flash in the model field.', 'bespoke-atelier' ),
					$model
				)
			);
		}

		return new WP_Error(
			'ba_invalid_model',
			sprintf(
				/* translators: %s: invalid model reference */
				__( 'Invalid Replicate model reference: %s. Use owner/name, owner/name:version, or a full Replicate model endpoint URL.', 'bespoke-atelier' ),
				$model
			)
		);
	}

	private function poll_prediction( $url ) {
		$attempts = 10;

		while ( $attempts > 0 ) {
			sleep( 2 );

			$response = wp_remote_get(
				$url,
				array(
					'headers' => array(
						'Authorization' => 'Bearer ' . $this->api_key,
					),
					'timeout' => 45,
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			if ( ! is_array( $body ) ) {
				return new WP_Error( 'ba_replicate_poll_empty', __( 'Replicate returned an invalid polling response.', 'bespoke-atelier' ) );
			}

			if ( isset( $body['status'] ) && in_array( $body['status'], array( 'starting', 'processing' ), true ) ) {
				$attempts--;
				continue;
			}

			return $body;
		}

		return new WP_Error( 'ba_replicate_timeout', __( 'Replicate took too long to finish the prediction.', 'bespoke-atelier' ) );
	}

	private function normalize_text_output( $output ) {
		if ( is_string( $output ) ) {
			return $output;
		}

		if ( is_array( $output ) ) {
			$chunks = array();

			foreach ( $output as $item ) {
				if ( is_string( $item ) ) {
					$chunks[] = $item;
				}
			}

			return trim( implode( '', $chunks ) );
		}

		return '';
	}

	private function extract_json( $text ) {
		$text = trim( (string) $text );

		if ( '' === $text ) {
			return null;
		}

		$decoded = json_decode( $text, true );

		if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
			return $decoded;
		}

		if ( preg_match( '/\{.*\}/s', $text, $matches ) ) {
			$decoded = json_decode( $matches[0], true );
			if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
				return $decoded;
			}
		}

		return null;
	}

	private function save_remote_file( $url, $filename ) {
		$response = wp_remote_get( $url, array( 'timeout' => 90 ) );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$file_bits = wp_remote_retrieve_body( $response );

		if ( '' === $file_bits ) {
			return new WP_Error( 'ba_empty_file', __( 'Generated file was empty.', 'bespoke-atelier' ) );
		}

		$unique_name = wp_generate_uuid4() . '-' . sanitize_file_name( $filename );
		$uploaded    = wp_upload_bits( $unique_name, null, $file_bits );

		if ( ! empty( $uploaded['error'] ) ) {
			return new WP_Error( 'ba_upload_bits', $uploaded['error'] );
		}

		$filetype = wp_check_filetype( $uploaded['file'] );
		$postarr  = array(
			'post_mime_type' => $filetype['type'],
			'post_title'     => sanitize_file_name( wp_basename( $uploaded['file'] ) ),
			'post_content'   => '',
			'post_status'    => 'inherit',
		);

		$attachment_id = wp_insert_attachment( $postarr, $uploaded['file'] );

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		$metadata = wp_generate_attachment_metadata( $attachment_id, $uploaded['file'] );
		wp_update_attachment_metadata( $attachment_id, $metadata );

		return array(
			'attachment_id' => $attachment_id,
			'url'           => wp_get_attachment_url( $attachment_id ),
		);
	}
}
