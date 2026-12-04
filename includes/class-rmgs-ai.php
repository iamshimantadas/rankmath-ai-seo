<?php
/**
 * AI requests for Gemini, OpenAI and DeepSeek.
 * One request per post. Only the JSON keys that are switched on are requested, and the
 * output token cap is derived from those keys, so no tokens are spent on unused fields.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RMGS_AI {

	/**
	 * @param array    $s      Settings (RMGS_Settings::get()).
	 * @param string   $prompt Prompt text.
	 * @param string[] $keys   JSON keys wanted back (seo_title, seo_description, ...).
	 * @return array{ok:bool,code:int,error:string,data:array,tin:int,tout:int}
	 */
	public static function generate( $s, $prompt, $keys ) {
		$pid   = $s['provider'];
		$conf  = $s['providers'][ $pid ];
		$model = RMGS_Settings::model_of( $conf, $pid );

		if ( '' === $conf['api_key'] ) {
			return self::fail( 0, 'No API key saved for ' . $pid . '.' );
		}

		$cap = self::output_cap( $keys, $pid, $model );

		if ( 'gemini' === $pid ) {
			return self::gemini( $conf['api_key'], $model, $prompt, $keys, $cap );
		}
		return self::openai_compat( $pid, $conf['api_key'], $model, $prompt, $cap );
	}

	/** Rough output budget: only the requested keys, with headroom for non-English text. It is a ceiling, not a cost. */
	public static function output_cap( $keys, $pid, $model ) {
		$map = array();
		foreach ( RMGS_Settings::field_defs() as $f ) {
			$map[ $f['key'] ] = $f['tokens'];
		}
		$sum = 40; // JSON braces/keys.
		foreach ( $keys as $k ) {
			$sum += isset( $map[ $k ] ) ? $map[ $k ] : 40;
		}
		$cap = max( 300, (int) ceil( $sum * 3 ) ); // x3: languages like Hindi/Arabic use many more tokens per character.

		if ( 'gemini' === $pid ) {
			// Thinking models count thinking tokens in this cap, so keep a safe floor.
			$cap = max( $cap, 1024 );
		} elseif ( 'openai' === $pid && preg_match( '/^(gpt-5|o\d)/i', $model ) ) {
			$cap = max( $cap, 2000 ); // Reasoning models spend part of the cap on hidden reasoning.
		}
		return $cap;
	}

	private static function fail( $code, $msg ) {
		return array( 'ok' => false, 'code' => (int) $code, 'error' => $msg, 'data' => array(), 'tin' => 0, 'tout' => 0 );
	}

	private static function parse_json( $text ) {
		$text  = trim( (string) $text );
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );
		if ( false === $start || false === $end || $end <= $start ) {
			return null;
		}
		return json_decode( substr( $text, $start, $end - $start + 1 ), true );
	}

	/* ------------------------------ Gemini ------------------------------ */

	private static function gemini( $api_key, $model, $prompt, $keys, $cap ) {
		$providers = RMGS_Settings::providers();
		$url       = sprintf( $providers['gemini']['endpoint'], rawurlencode( $model ) );

		$props = array();
		foreach ( $keys as $k ) {
			$props[ $k ] = array( 'type' => 'STRING' );
		}

		$body = array(
			'contents'         => array(
				array(
					'role'  => 'user',
					'parts' => array( array( 'text' => $prompt ) ),
				),
			),
			'generationConfig' => array(
				'temperature'      => 0.4,
				'maxOutputTokens'  => $cap,
				'responseMimeType' => 'application/json',
				'responseSchema'   => array(
					'type'       => 'OBJECT',
					'properties' => $props,
					'required'   => array_values( $keys ),
				),
			),
		);

		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 60,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $api_key,
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return self::fail( 0, $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( 200 !== $code ) {
			$msg = ( is_array( $json ) && isset( $json['error']['message'] ) ) ? $json['error']['message'] : 'HTTP ' . $code;
			return self::fail( $code, $msg );
		}

		$tin  = isset( $json['usageMetadata']['promptTokenCount'] ) ? (int) $json['usageMetadata']['promptTokenCount'] : 0;
		$tout = ( isset( $json['usageMetadata']['candidatesTokenCount'] ) ? (int) $json['usageMetadata']['candidatesTokenCount'] : 0 )
			+ ( isset( $json['usageMetadata']['thoughtsTokenCount'] ) ? (int) $json['usageMetadata']['thoughtsTokenCount'] : 0 );

		$text = '';
		if ( isset( $json['candidates'][0]['content']['parts'] ) && is_array( $json['candidates'][0]['content']['parts'] ) ) {
			foreach ( $json['candidates'][0]['content']['parts'] as $part ) {
				if ( ! empty( $part['thought'] ) ) {
					continue;
				}
				if ( isset( $part['text'] ) ) {
					$text .= $part['text'];
				}
			}
		}

		if ( '' === trim( $text ) ) {
			$reason = '';
			if ( isset( $json['promptFeedback']['blockReason'] ) ) {
				$reason = 'blocked: ' . $json['promptFeedback']['blockReason'];
			} elseif ( isset( $json['candidates'][0]['finishReason'] ) ) {
				$reason = 'finish reason: ' . $json['candidates'][0]['finishReason'];
			}
			$r        = self::fail( 200, 'Empty response from Gemini' . ( $reason ? ' (' . $reason . ')' : '' ) );
			$r['tin'] = $tin;
			$r['tout'] = $tout;
			return $r;
		}

		return self::finish( $text, $tin, $tout );
	}

	/* ------------------------ OpenAI / DeepSeek ------------------------- */

	private static function openai_compat( $pid, $api_key, $model, $prompt, $cap ) {
		$providers = RMGS_Settings::providers();
		$url       = $providers[ $pid ]['endpoint'];

		$body = array(
			'model'           => $model,
			'messages'        => array(
				array( 'role' => 'system', 'content' => 'You are an SEO editor. Reply with one JSON object only.' ),
				array( 'role' => 'user', 'content' => $prompt ),
			),
			'response_format' => array( 'type' => 'json_object' ),
		);

		if ( 'openai' === $pid ) {
			$body['max_completion_tokens'] = $cap;
			// Reasoning models (gpt-5*, o-series) reject a custom temperature.
			if ( ! preg_match( '/^(gpt-5|o\d)/i', $model ) ) {
				$body['temperature'] = 0.4;
			}
		} else {
			$body['max_tokens']  = $cap;
			$body['temperature'] = 0.4;
		}

		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 90,
				'headers' => array(
					'Content-Type'  => 'application/json',
					'Authorization' => 'Bearer ' . $api_key,
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $res ) ) {
			return self::fail( 0, $res->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$json = json_decode( wp_remote_retrieve_body( $res ), true );

		if ( 200 !== $code ) {
			$msg = ( is_array( $json ) && isset( $json['error']['message'] ) ) ? $json['error']['message'] : 'HTTP ' . $code;
			return self::fail( $code, $msg );
		}

		$tin  = isset( $json['usage']['prompt_tokens'] ) ? (int) $json['usage']['prompt_tokens'] : 0;
		$tout = isset( $json['usage']['completion_tokens'] ) ? (int) $json['usage']['completion_tokens'] : 0;

		$text   = isset( $json['choices'][0]['message']['content'] ) ? (string) $json['choices'][0]['message']['content'] : '';
		$finish = isset( $json['choices'][0]['finish_reason'] ) ? (string) $json['choices'][0]['finish_reason'] : '';

		if ( '' === trim( $text ) || 'length' === $finish ) {
			$r         = self::fail( 200, 'length' === $finish ? 'Reply was cut off by the token cap.' : 'Empty response from the model.' );
			$r['tin']  = $tin;
			$r['tout'] = $tout;
			return $r;
		}

		return self::finish( $text, $tin, $tout );
	}

	private static function finish( $text, $tin, $tout ) {
		$data = self::parse_json( $text );
		if ( ! is_array( $data ) ) {
			$r         = self::fail( 200, 'Could not read JSON from the AI reply.' );
			$r['tin']  = $tin;
			$r['tout'] = $tout;
			return $r;
		}
		return array( 'ok' => true, 'code' => 200, 'error' => '', 'data' => $data, 'tin' => $tin, 'tout' => $tout );
	}
}
