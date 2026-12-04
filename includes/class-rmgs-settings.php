<?php
/**
 * Settings: defaults, provider registry, sanitizing.
 * Everything is stored in ONE row of the wp_options table: option name "rmgs_settings" (autoload = no).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RMGS_Settings {

	const OPT = 'rmgs_settings';

	/**
	 * AI providers. 'daily' 0 = no daily cap enforced by the plugin.
	 */
	public static function providers() {
		return array(
			'gemini'   => array(
				'label'         => 'Google Gemini',
				'endpoint'      => 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
				'models'        => array(
					'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash-Lite (free tier, recommended)',
					'gemini-2.5-flash-lite' => 'Gemini 2.5 Flash-Lite',
					'gemini-2.5-flash'      => 'Gemini 2.5 Flash',
				),
				'default_model' => 'gemini-3.5-flash-lite',
				'rpm'           => 15,
				'daily'         => 500,
				'key_url'       => 'https://aistudio.google.com/apikey',
				'note'          => 'Free tier: 15 requests per minute and 500 requests per day. Those are the defaults below.',
			),
			'openai'   => array(
				'label'         => 'OpenAI (ChatGPT API)',
				'endpoint'      => 'https://api.openai.com/v1/chat/completions',
				'models'        => array(
					'gpt-4.1-mini' => 'GPT-4.1 mini (good quality, low cost)',
					'gpt-4.1-nano' => 'GPT-4.1 nano (cheapest)',
					'gpt-4o-mini'  => 'GPT-4o mini',
				),
				'default_model' => 'gpt-4.1-mini',
				'rpm'           => 60,
				'daily'         => 0,
				'key_url'       => 'https://platform.openai.com/api-keys',
				'note'          => 'Paid API. Set a daily request cap below if you want a spending guard (0 = no cap).',
			),
			'deepseek' => array(
				'label'         => 'DeepSeek',
				'endpoint'      => 'https://api.deepseek.com/chat/completions',
				'models'        => array(
					'deepseek-chat' => 'DeepSeek Chat (deepseek-chat)',
				),
				'default_model' => 'deepseek-chat',
				'rpm'           => 60,
				'daily'         => 0,
				'key_url'       => 'https://platform.deepseek.com/api_keys',
				'note'          => 'Paid API with very low prices. Set a daily request cap below if you want a spending guard (0 = no cap).',
			),
		);
	}

	/**
	 * What the AI can update. 'key' = JSON key asked from the model, 'tokens' = rough output tokens.
	 */
	public static function field_defs() {
		return array(
			'meta_title'       => array( 'label' => 'Rank Math meta title', 'key' => 'seo_title', 'default' => 1, 'tokens' => 25, 'image' => false, 'limit' => 60, 'rule' => 'max 60 characters' ),
			'meta_description' => array( 'label' => 'Rank Math meta description', 'key' => 'seo_description', 'default' => 1, 'tokens' => 55, 'image' => false, 'limit' => 160, 'rule' => 'max 160 characters' ),
			'slug'             => array( 'label' => 'Post slug (URL)', 'key' => 'slug', 'default' => 0, 'tokens' => 20, 'image' => false, 'limit' => 60, 'rule' => 'lowercase words separated by hyphens, 3-6 words, max 60 characters' ),
			'focus_keyword'    => array( 'label' => 'Rank Math focus keyword', 'key' => 'focus_keyword', 'default' => 0, 'tokens' => 12, 'image' => false, 'limit' => 60, 'rule' => 'the main search phrase, 1-4 words, lowercase' ),
			'img_title'        => array( 'label' => 'Featured image title', 'key' => 'image_title', 'default' => 1, 'tokens' => 30, 'image' => true, 'limit' => 70, 'rule' => 'max 70 characters, descriptive title of the featured image' ),
			'img_alt'          => array( 'label' => 'Featured image alt text', 'key' => 'image_alt', 'default' => 1, 'tokens' => 45, 'image' => true, 'limit' => 125, 'rule' => 'max 125 characters, plain descriptive alt text, do not start with "image of"' ),
			'img_desc'         => array( 'label' => 'Featured image description', 'key' => 'image_description', 'default' => 0, 'tokens' => 90, 'image' => true, 'limit' => 300, 'rule' => 'one or two sentences, max 300 characters, describing the featured image in the context of the page' ),
		);
	}

	public static function defaults() {
		$prov = array();
		foreach ( self::providers() as $id => $p ) {
			$prov[ $id ] = array(
				'api_key'      => '',
				'model'        => $p['default_model'],
				'custom_model' => '',
				'rpm'          => $p['rpm'],
				'daily_limit'  => $p['daily'],
			);
		}
		$fields = array();
		foreach ( self::field_defs() as $k => $f ) {
			$fields[ $k ] = $f['default'];
		}
		return array(
			'provider'     => 'gemini',
			'providers'    => $prov,
			'fields'       => $fields,
			'post_types'   => array( 'post' ),
			'max_chars'    => 1200,
			'instructions' => '',
		);
	}

	/**
	 * Post types an admin can choose from (public, minus media).
	 */
	public static function selectable_post_types() {
		$types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $types['attachment'] );
		return $types;
	}

	public static function get() {
		$raw = get_option( self::OPT, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$s   = self::defaults();
		$provs = self::providers();

		// --- migrate settings saved by version 1 (single Gemini key) ---
		if ( isset( $raw['api_key'] ) && ! isset( $raw['providers'] ) ) {
			$s['providers']['gemini']['api_key'] = (string) $raw['api_key'];
			if ( ! empty( $raw['model'] ) ) {
				if ( isset( $provs['gemini']['models'][ $raw['model'] ] ) ) {
					$s['providers']['gemini']['model'] = $raw['model'];
				} else {
					$s['providers']['gemini']['model']        = 'custom';
					$s['providers']['gemini']['custom_model'] = (string) $raw['model'];
				}
			}
			if ( isset( $raw['rpm'] ) ) {
				$s['providers']['gemini']['rpm'] = (int) $raw['rpm'];
			}
			if ( isset( $raw['daily_limit'] ) ) {
				$s['providers']['gemini']['daily_limit'] = (int) $raw['daily_limit'];
			}
			if ( isset( $raw['update_image'] ) && ! $raw['update_image'] ) {
				$s['fields']['img_title'] = 0;
				$s['fields']['img_alt']   = 0;
			}
		}

		if ( isset( $raw['provider'] ) && isset( $provs[ $raw['provider'] ] ) ) {
			$s['provider'] = $raw['provider'];
		}
		if ( isset( $raw['providers'] ) && is_array( $raw['providers'] ) ) {
			foreach ( $provs as $id => $p ) {
				if ( isset( $raw['providers'][ $id ] ) && is_array( $raw['providers'][ $id ] ) ) {
					$s['providers'][ $id ] = array_merge( $s['providers'][ $id ], array_intersect_key( $raw['providers'][ $id ], $s['providers'][ $id ] ) );
				}
			}
		}
		if ( isset( $raw['fields'] ) && is_array( $raw['fields'] ) ) {
			foreach ( $s['fields'] as $k => $v ) {
				if ( isset( $raw['fields'][ $k ] ) ) {
					$s['fields'][ $k ] = (int) ! empty( $raw['fields'][ $k ] );
				}
			}
		}
		if ( ! empty( $raw['post_types'] ) && is_array( $raw['post_types'] ) ) {
			$s['post_types'] = array_values( $raw['post_types'] );
		}
		if ( isset( $raw['max_chars'] ) ) {
			$s['max_chars'] = max( 300, min( 6000, (int) $raw['max_chars'] ) );
		}
		if ( isset( $raw['instructions'] ) ) {
			$s['instructions'] = (string) $raw['instructions'];
		}
		return $s;
	}

	/** Model ID that will be sent to the API for a provider config. */
	public static function model_of( $conf, $provider_id ) {
		$provs = self::providers();
		$m     = isset( $conf['model'] ) ? (string) $conf['model'] : '';
		if ( 'custom' === $m && '' !== trim( (string) $conf['custom_model'] ) ) {
			return trim( $conf['custom_model'] );
		}
		if ( '' === $m || 'custom' === $m || ! isset( $provs[ $provider_id ] ) ) {
			return $provs[ $provider_id ]['default_model'];
		}
		return $m;
	}

	public static function sanitize( $in ) {
		$old   = self::get();
		$in    = is_array( $in ) ? $in : array();
		$provs = self::providers();
		$out   = self::defaults();

		$out['provider'] = ( isset( $in['provider'] ) && isset( $provs[ $in['provider'] ] ) ) ? $in['provider'] : $old['provider'];

		foreach ( $provs as $id => $p ) {
			$src = ( isset( $in['providers'][ $id ] ) && is_array( $in['providers'][ $id ] ) ) ? $in['providers'][ $id ] : array();

			$key = isset( $src['api_key'] ) ? trim( sanitize_text_field( $src['api_key'] ) ) : '';
			if ( ! empty( $src['clear_key'] ) ) {
				$key = '';
			} elseif ( '' === $key ) {
				$key = $old['providers'][ $id ]['api_key'];
			}

			$model = isset( $src['model'] ) ? (string) $src['model'] : $p['default_model'];
			if ( 'custom' !== $model && ! isset( $p['models'][ $model ] ) ) {
				$model = $p['default_model'];
			}
			$custom = isset( $src['custom_model'] ) ? preg_replace( '/[^A-Za-z0-9._:\-\/]/', '', (string) $src['custom_model'] ) : '';

			$out['providers'][ $id ] = array(
				'api_key'      => $key,
				'model'        => $model,
				'custom_model' => $custom,
				'rpm'          => max( 1, min( 600, isset( $src['rpm'] ) ? absint( $src['rpm'] ) : $p['rpm'] ) ),
				'daily_limit'  => isset( $src['daily_limit'] ) ? absint( $src['daily_limit'] ) : $p['daily'],
			);
		}

		foreach ( array_keys( self::field_defs() ) as $k ) {
			$out['fields'][ $k ] = isset( $in['fields'][ $k ] ) ? 1 : 0;
		}

		$allowed = array_keys( self::selectable_post_types() );
		$pt      = isset( $in['post_types'] ) ? array_map( 'sanitize_key', (array) $in['post_types'] ) : array();
		$pt      = array_values( array_intersect( $pt, $allowed ) );
		$out['post_types'] = $pt ? $pt : array( 'post' );

		$out['max_chars'] = max( 300, min( 6000, isset( $in['max_chars'] ) ? absint( $in['max_chars'] ) : 1200 ) );

		$instr = isset( $in['instructions'] ) ? sanitize_textarea_field( (string) $in['instructions'] ) : '';
		$out['instructions'] = mb_substr( $instr, 0, 1000 );

		return $out;
	}
}
