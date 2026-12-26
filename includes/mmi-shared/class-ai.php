<?php
/**
 * MMI_AI — one AI provider setup for every MMI plugin: OpenAI, Anthropic
 * (Claude), Google Gemini, Mistral or DeepSeek, each connected with an API key.
 * Claude and OpenAI can also connect with the person's own plan, through the
 * provider's program they signed in on the site's own server: Claude Code with a
 * Pro or Max plan (MMI_AI_Claude_Code), Codex with a ChatGPT plan (MMI_AI_Codex).
 *
 * mmi-seo, mmi-data-pipeline and any other plugin share one provider, one key
 * per provider and one daily cap: a store sets AI up once, whichever plugin it
 * installed first. Settings live under neutral `mmi_ai_*` keys;
 * move_legacy_settings() copies mmi-seo's own `mmi_seo_ai_*` keys across once
 * and leaves them in place.
 *
 * Cost rules built in, because every request is billed by the provider to
 * whoever owns the key:
 *   - nothing is sent until a key is saved, a provider is chosen, and a person
 *     clicks or runs a bulk action in the calling plugin;
 *   - a plan is only used while a person is there (one call at a time);
 *   - a daily request cap (default 100) stops everything for the rest of the
 *     day, bulk included, across every plugin;
 *   - requests and the tokens each provider reports are counted per day, so
 *     the bill holds no surprises.
 * Checking a key lists the provider's models, which is free.
 *
 * Two wire formats cover the five providers: Anthropic's Messages API, and
 * OpenAI's chat completions, which Gemini (its OpenAI-compatible endpoint),
 * Mistral and DeepSeek also speak. DeepSeek's API can't see pictures.
 *
 * Keys are stored through MMI_Settings under secret-named keys, so they are
 * encrypted at rest (MMI_Credentials), and never reach the browser.
 *
 * Seams (neutral names, ADR-0012 addendum):
 *  - 'mmi_ai_settings_location'  where people set AI up, for messages ("SEO → AI").
 *  - 'mmi_ai_claude_code_run', 'mmi_ai_claude_code_billed_allowed'  see MMI_AI_Claude_Code.
 *
 * Do not hand-edit this file in a single plugin; edit the canonical source in
 * mmi-admin/lib/mmi-shared/ and run lib/sync-to-plugins.sh.
 *
 * @package MMI_Shared
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

if ( ! class_exists( 'MMI_AI' ) ) :

	class MMI_AI {

		const LOG_CATEGORY = 'integrations';
		const TIMEOUT      = 30;
		const MAX_TOKENS   = 2000; // generous: reasoning models spend part of it thinking; only used tokens are billed
		const USAGE_DAYS   = 31;
		const DEFAULT_CAP  = 100;

		/** Settings are stored as PREFIX . key; mmi-seo stored them as LEGACY_PREFIX . key. */
		const PREFIX        = 'mmi_ai_';
		const LEGACY_PREFIX = 'mmi_seo_ai_';
		const MOVED_FLAG    = 'mmi_ai_settings_moved';

		const OPT_PROVIDER = 'provider';
		const OPT_LANGUAGE = 'language';
		const OPT_CAP      = 'daily_limit';
		const OPT_USAGE    = 'usage';

		/** Provider value mmi-seo's own settings use for "Claude subscription"; provider() rewrites it to anthropic + plan. */
		const LEGACY_PLAN = 'claude_code';
		const ACCESS_PLAN = 'plan';
		const ACCESS_KEY  = 'key';

		/** Throttler profile: one request at a time, with room for the provider's own limits. */
		const THROTTLE = array( 'min_gap_ms' => 500, 'backoff_ms' => 5000, 'max_backoff_ms' => 60000, 'transient_ttl' => 120 );

		/** Models never offered: they can't write text. */
		const NOT_TEXT = '/embed|tts|whisper|dall-e|image|audio|realtime|moderation|transcri|search|codex|computer-use|ocr|davinci|babbage|aqa|imagen|veo|learnlm|gemma/i';

		/**
		 * slug => wire format, API base, whether it reads pictures, preferred model
		 * patterns (first match among the account's models wins), where to get a key.
		 */
		const PROVIDERS = array(
			'openai'    => array(
				'name'    => 'OpenAI',
				'format'  => 'openai',
				'base'    => 'https://api.openai.com/v1/',
				'vision'  => true,
				'prefer'  => array( '/^gpt-5(\.\d+)?-mini$/', '/^gpt-4\.1-mini$/', '/^gpt-4o-mini$/', '/^gpt-.*mini$/' ),
				'keys'    => 'https://platform.openai.com/api-keys',
				'pricing' => 'https://openai.com/api/pricing/',
			),
			'anthropic' => array(
				'name'    => 'Claude (Anthropic)',
				'format'  => 'anthropic',
				'base'    => 'https://api.anthropic.com/v1/',
				'vision'  => true,
				'prefer'  => array( '/haiku/', '/sonnet/' ),
				'keys'    => 'https://console.anthropic.com/settings/keys',
				'pricing' => 'https://www.anthropic.com/pricing#api',
			),
			'gemini'    => array(
				'name'    => 'Google Gemini',
				'format'  => 'openai',
				'base'    => 'https://generativelanguage.googleapis.com/v1beta/openai/',
				'vision'  => true,
				'prefer'  => array( '/^gemini-[\d.]+-flash$/', '/^gemini-flash-latest$/', '/flash(?!.*(lite|live|exp|preview|thinking))/', '/flash/' ),
				'keys'    => 'https://aistudio.google.com/apikey',
				'pricing' => 'https://ai.google.dev/gemini-api/docs/pricing',
			),
			'mistral'   => array(
				'name'         => 'Mistral',
				'format'       => 'openai',
				'base'         => 'https://api.mistral.ai/v1/',
				'vision'       => true,
				'image_string' => true, // Mistral takes image_url as a plain string
				'prefer'       => array( '/^mistral-small-latest$/', '/^mistral-medium-latest$/', '/^pixtral-large-latest$/' ),
				'keys'         => 'https://console.mistral.ai/api-keys',
				'pricing'      => 'https://mistral.ai/pricing#api-pricing',
			),
			'deepseek'  => array(
				'name'    => 'DeepSeek',
				'format'  => 'openai',
				'base'    => 'https://api.deepseek.com/',
				'vision'  => false,
				'prefer'  => array( '/^deepseek-chat$/' ),
				'keys'    => 'https://platform.deepseek.com/api_keys',
				'pricing' => 'https://api-docs.deepseek.com/quick_start/pricing',
			),
		);

		/* ── Settings ────────────────────────────────────────────────────── */

		/** A setting ('provider', 'openai_api_key', …). */
		/** The last call this request made: { model, input, output, usd (null when not reported), at }, or null (last()). */
		private static $last = null;

		/**
		 * The last call this request made, for a caller that keeps its own record of what calls cost (mmi-seo's
		 * estimator). usd is the price the provider reports for the call (the Claude CLI's total_cost_usd: what the
		 * same tokens would bill on the API), or null when it reports none.
		 *
		 * @return array{model:string, input:int, output:int, usd:float|null, at:int}|null
		 */
		public static function last(): ?array {
			return self::$last;
		}

		/** Keep the latest call's model, token counts and cost for last(). */
		private static function remember( string $model, int $input, int $output, ?float $usd ): void {
			self::$last = array( 'model' => $model, 'input' => $input, 'output' => $output, 'usd' => $usd, 'at' => time() );
		}

		/**
		 * The plan's own usage windows, as the site last read them (filter 'mmi_ai_plan_usage': a site that can read
		 * its Claude sign-in answers), or null when nothing answers or another provider writes.
		 *
		 * @return array{five_hour:float, seven_day:float, extra_on:bool, at:int}|null
		 */
		public static function plan_usage(): ?array {
			$u = self::provider() === 'openai' ? null : apply_filters( 'mmi_ai_plan_usage', null );
			if ( ! is_array( $u ) || ! isset( $u['five_hour'], $u['seven_day'] ) ) {
				return null;
			}
			return array( 'five_hour' => (float) $u['five_hour'], 'seven_day' => (float) $u['seven_day'], 'extra_on' => ! empty( $u['extra_on'] ), 'at' => (int) ( $u['at'] ?? 0 ) );
		}

		/** A shared AI setting (stored as PREFIX . $key), after the one-time move from mmi-seo's keys. */
		public static function get( string $key, $default = false ) {
			self::move_legacy_settings();
			return MMI_Settings::get( self::PREFIX . $key, $default );
		}

		/** Save a shared AI setting under PREFIX . $key. */
		public static function set( string $key, $value ): bool {
			self::move_legacy_settings();
			return MMI_Settings::set( self::PREFIX . $key, $value );
		}

		/** Every setting key, for moving them and for tests. */
		public static function setting_keys(): array {
			$keys = array( self::OPT_PROVIDER, self::OPT_LANGUAGE, self::OPT_CAP, self::OPT_USAGE, 'claude_code_model', 'claude_code_paused', 'claude_code_billed', 'codex_model' );
			foreach ( array_keys( self::PROVIDERS ) as $slug ) {
				array_push( $keys, $slug . '_access', $slug . '_api_key', $slug . '_model', $slug . '_models' );
			}
			return $keys;
		}

		/**
		 * Once per site: copy mmi-seo's AI settings (LEGACY_PREFIX keys) to the
		 * shared keys. Only fills a shared key that isn't there yet; mmi-seo's
		 * keys are left as they are. After this, only the shared keys are read, so a
		 * key cleared later can't come back from an old copy.
		 */
		public static function move_legacy_settings(): void {
			static $done = false;
			if ( $done ) {
				return;
			}
			$done = true;
			if ( MMI_Settings::get( self::MOVED_FLAG, '' ) ) {
				return;
			}
			$missing = new stdClass();
			foreach ( self::setting_keys() as $key ) {
				$old = MMI_Settings::get( self::LEGACY_PREFIX . $key, $missing );
				if ( $old !== $missing && MMI_Settings::get( self::PREFIX . $key, $missing ) === $missing ) {
					MMI_Settings::set( self::PREFIX . $key, $old );
				}
			}
			MMI_Settings::set( self::MOVED_FLAG, gmdate( 'c' ) );
		}

		/** Where people set AI up, named in messages. */
		public static function where(): string {
			return (string) apply_filters( 'mmi_ai_settings_location', __( 'the AI settings', 'mmi-shared' ) );
		}

		/** The chosen provider's slug, or '' when none (or an unknown one) is set. */
		public static function provider(): string {
			$slug = (string) self::get( self::OPT_PROVIDER, '' );
			if ( $slug === self::LEGACY_PLAN ) {
				self::set( self::OPT_PROVIDER, 'anthropic' );
				self::set( 'anthropic_access', self::ACCESS_PLAN );
				$slug = 'anthropic';
			}
			return isset( self::PROVIDERS[ $slug ] ) ? $slug : '';
		}

		/** A provider's display name, or the slug itself when unknown. */
		public static function name( string $slug ): string {
			return self::PROVIDERS[ $slug ]['name'] ?? $slug;
		}

		/** The class that writes on each provider's plan. Both answer the same calls. */
		const PLANS = array( 'anthropic' => 'MMI_AI_Claude_Code', 'openai' => 'MMI_AI_Codex' );

		/** The chosen provider's plan class, when it connects by plan ('' with an API key or no provider). */
		private static function plan(): string {
			return self::on_subscription() ? self::PLANS[ self::provider() ] : '';
		}

		/**
		 * Whether a provider's plan can be used here instead of an API key: the person signs the provider's own unmodified
		 * program in on their own server with their own plan. Claude: code.claude.com/docs/en/legal-and-compliance, "Can
		 * customers offer Claude Code in their products?". ChatGPT: Codex's documented non-interactive mode. Gemini isn't
		 * proven unable to read the server's files, Mistral's terms don't allow it, and DeepSeek has no plan (mmi-seo's
		 * docs/architecture.md). A plan that isn't available is never shown.
		 *
		 * @return array{available:bool, label:string, note:string}
		 */
		public static function plan_info( string $slug ): array {
			if ( $slug === 'openai' ) {
				return array( 'available' => true, 'label' => __( 'ChatGPT plan', 'mmi-shared' ), 'note' => __( 'Uses OpenAI\'s Codex signed in to ChatGPT on this server. Requests count against the plan\'s Codex limits; nothing is billed per request.', 'mmi-shared' ) );
			}
			if ( $slug !== 'anthropic' ) {
				// Worded for MMI SEO 2.4.0 and older, whose AI tab still shows it greyed out until that plugin updates.
				return array( 'available' => false, 'label' => __( 'Plan', 'mmi-shared' ), 'note' => __( 'Not available. Use an API key.', 'mmi-shared' ) );
			}
			if ( ! MMI_AI_Claude_Code::billed_allowed() ) {
				return array( 'available' => true, 'label' => __( 'Claude Pro or Max plan', 'mmi-shared' ), 'note' => __( 'Uses Claude Code signed in on this server; nothing is billed per request.', 'mmi-shared' ) );
			}
			return array( 'available' => true, 'label' => __( 'Claude plan or Claude Code sign-in', 'mmi-shared' ), 'note' => __( 'Uses Claude Code signed in on this server. With a Claude Pro or Max plan nothing is billed per request; with an Anthropic Console account each request is billed to it.', 'mmi-shared' ) );
		}

		/** How a provider connects: 'plan' where its plan is offered and chosen, else 'key'. */
		public static function access( string $slug ): string {
			$plan = self::plan_info( $slug )['available'] && self::get( $slug . '_access', self::ACCESS_KEY ) === self::ACCESS_PLAN;
			return $plan ? self::ACCESS_PLAN : self::ACCESS_KEY;
		}

		/** Writing on a plan rather than a billed API key. */
		public static function on_subscription(): bool {
			$slug = self::provider();
			return $slug !== '' && self::access( $slug ) === self::ACCESS_PLAN;
		}

		/** Writing costs money per request: an API key, or a Claude Code sign-in that isn't a plan. */
		public static function billed(): bool {
			$plan = self::plan();
			return $plan === '' || $plan::billed();
		}

		/** Who writes, for people: "Claude Pro or Max plan", "ChatGPT plan", the billed sign-in, or the provider's name. */
		public static function label(): string {
			if ( ! self::on_subscription() ) {
				return self::name( self::provider() );
			}
			if ( self::provider() === 'openai' ) {
				return __( 'ChatGPT plan', 'mmi-shared' );
			}
			return self::billed() ? __( 'Claude Code sign-in, billed per request', 'mmi-shared' ) : __( 'Claude Pro or Max plan', 'mmi-shared' );
		}

		/** Bulk runs need an API key: a plan writes one item at a time, by a person's click. */
		public static function bulk_allowed(): bool {
			return ! self::on_subscription() && self::ready();
		}

		/** The saved key for a provider ('' when none). Server-side only. */
		public static function key( string $slug ): string {
			return isset( self::PROVIDERS[ $slug ] ) ? trim( (string) self::get( $slug . '_api_key', '' ) ) : '';
		}

		/** The model a provider writes with: the plan's own, else the saved one ('' when none). */
		public static function model( string $slug ): string {
			if ( self::access( $slug ) === self::ACCESS_PLAN ) {
				return self::PLANS[ $slug ]::model();
			}
			return trim( (string) self::get( $slug . '_model', '' ) );
		}

		/** The chosen provider's model by the name people know it by: "Haiku", "GPT-6-Luna", or its id. */
		public static function model_name(): string {
			$model = self::model( self::provider() );
			$plan  = self::plan();
			return (string) ( $plan !== '' ? ( $plan::models()[ $model ] ?? $model ) : $model );
		}

		/** Models the provider listed for this key at the last check. */
		public static function models( string $slug ): array {
			$models = self::get( $slug . '_models', array() );
			return is_array( $models ) ? $models : array();
		}

		/** Ready to write: a provider is chosen and has a key and a model (or a signed-in plan). */
		public static function ready(): bool {
			$slug = self::provider();
			if ( $slug !== '' && self::access( $slug ) === self::ACCESS_PLAN ) {
				return self::PLANS[ $slug ]::ready();
			}
			return $slug !== '' && self::key( $slug ) !== '' && self::model( $slug ) !== '';
		}

		/** Whether the chosen provider (or its plan) can read images. */
		public static function sees_pictures(): bool {
			return self::on_subscription() || ! empty( self::PROVIDERS[ self::provider() ]['vision'] );
		}

		/** Requests allowed per day across every plugin (default DEFAULT_CAP). */
		public static function daily_cap(): int {
			return max( 0, (int) self::get( self::OPT_CAP, self::DEFAULT_CAP ) );
		}

		/** The language replies are written in: the setting, or the site's own. */
		public static function language(): string {
			$set = trim( (string) self::get( self::OPT_LANGUAGE, '' ) );
			return $set !== '' ? $set : sprintf( 'the language of the locale "%s"', get_locale() );
		}

		/* ── Usage ───────────────────────────────────────────────────────── */

		/** date => { requests, input, output, failed }, newest last. */
		public static function usage(): array {
			$usage = self::get( self::OPT_USAGE, array() );
			$usage = is_string( $usage ) ? json_decode( $usage, true ) : $usage;
			return is_array( $usage ) ? $usage : array();
		}

		/** Today's usage row (site time zone), zeros when nothing was sent yet. */
		public static function today(): array {
			return self::usage()[ wp_date( 'Y-m-d' ) ] ?? array( 'requests' => 0, 'input' => 0, 'output' => 0, 'failed' => 0 );
		}

		/** Requests still allowed today. */
		public static function remaining_today(): int {
			return max( 0, self::daily_cap() - (int) self::today()['requests'] );
		}

		/** Add one request and its tokens to today's row, keeping the last USAGE_DAYS days. */
		private static function record_usage( bool $ok, int $input, int $output ): void {
			$usage = self::usage();
			$day   = wp_date( 'Y-m-d' );
			$row   = $usage[ $day ] ?? array( 'requests' => 0, 'input' => 0, 'output' => 0, 'failed' => 0 );
			$row['requests']++;
			$row['input']  += $input;
			$row['output'] += $output;
			if ( ! $ok ) {
				$row['failed']++;
			}
			$usage[ $day ] = $row;
			ksort( $usage );
			self::set( self::OPT_USAGE, wp_json_encode( array_slice( $usage, -self::USAGE_DAYS, null, true ) ) );
		}

		/* ── Provider API ────────────────────────────────────────────────── */

		/**
		 * The text-writing models a key can use, newest first as the provider lists
		 * them. Free: listing models is not billed.
		 *
		 * @return string[]|WP_Error
		 */
		public static function list_models( string $slug, string $key ) {
			$p = self::PROVIDERS[ $slug ] ?? null;
			if ( ! $p ) {
				return new WP_Error( 'mmi_ai_provider', __( 'Unknown AI provider.', 'mmi-shared' ) );
			}
			$response = wp_remote_get( $p['base'] . 'models' . ( $slug === 'anthropic' ? '?limit=100' : '' ), array( 'timeout' => 15, 'headers' => self::headers( $slug, $key ) ) );
			$body     = self::parse( $slug, $response );
			if ( is_wp_error( $body ) ) {
				return $body;
			}
			$ids = array();
			foreach ( (array) ( $body['data'] ?? $body['models'] ?? array() ) as $row ) {
				$id = (string) ( is_array( $row ) ? ( $row['id'] ?? $row['name'] ?? '' ) : $row );
				$id = (string) preg_replace( '#^models/#', '', $id ); // Gemini prefixes ids with "models/"
				if ( $id !== '' && ! preg_match( self::NOT_TEXT, $id ) ) {
					$ids[] = $id;
				}
			}
			return array_values( array_unique( $ids ) );
		}

		/** The model to preselect among those a key can use. */
		public static function preferred_model( string $slug, array $models ): string {
			foreach ( self::PROVIDERS[ $slug ]['prefer'] ?? array() as $pattern ) {
				foreach ( $models as $id ) {
					if ( preg_match( $pattern, $id ) ) {
						return $id;
					}
				}
			}
			return (string) ( $models[0] ?? '' );
		}

		/** Auth and content-type headers for the provider's wire format. */
		private static function headers( string $slug, string $key ): array {
			if ( self::PROVIDERS[ $slug ]['format'] === 'anthropic' ) {
				return array( 'x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json' );
			}
			return array( 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' );
		}

		/**
		 * The request body for one completion.
		 *
		 * @param array|null $image { mime, data (base64) }
		 */
		public static function build_body( string $slug, string $model, string $system, string $user, ?array $image ): array {
			$p = self::PROVIDERS[ $slug ];
			if ( $p['format'] === 'anthropic' ) {
				$content = array();
				if ( $image ) {
					$content[] = array( 'type' => 'image', 'source' => array( 'type' => 'base64', 'media_type' => $image['mime'], 'data' => $image['data'] ) );
				}
				$content[] = array( 'type' => 'text', 'text' => $user );
				return array(
					'model'      => $model,
					'max_tokens' => self::MAX_TOKENS,
					'system'     => $system,
					'messages'   => array( array( 'role' => 'user', 'content' => $content ) ),
				);
			}

			$content = $user;
			if ( $image ) {
				$url     = 'data:' . $image['mime'] . ';base64,' . $image['data'];
				$content = array(
					array( 'type' => 'text', 'text' => $user ),
					array( 'type' => 'image_url', 'image_url' => ! empty( $p['image_string'] ) ? $url : array( 'url' => $url, 'detail' => 'low' ) ),
				);
			}
			$body = array(
				'model'    => $model,
				'messages' => array(
					array( 'role' => 'system', 'content' => $system ),
					array( 'role' => 'user', 'content' => $content ),
				),
			);
			// OpenAI's newer models refuse max_tokens; the others don't know max_completion_tokens.
			$body[ $slug === 'openai' ? 'max_completion_tokens' : 'max_tokens' ] = self::MAX_TOKENS;
			return $body;
		}

		/**
		 * Decoded JSON body of a provider response, or WP_Error saying what to do.
		 *
		 * @param array|WP_Error $response wp_remote_* result.
		 * @return array|WP_Error
		 */
		private static function parse( string $slug, $response ) {
			$name = self::name( $slug );
			if ( is_wp_error( $response ) ) {
				/* translators: 1: provider, 2: error */
				return new WP_Error( 'mmi_ai_http', sprintf( __( '%1$s didn\'t answer: %2$s', 'mmi-shared' ), $name, $response->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			$body = is_array( $body ) ? $body : array();
			if ( $code === 200 ) {
				return $body;
			}

			$err     = $body['error'] ?? ( $body[0]['error'] ?? array() ); // Gemini can wrap its error in a list
			$message = is_array( $err ) ? (string) ( $err['message'] ?? '' ) : (string) $err;
			$type    = is_array( $err ) ? strtolower( (string) ( $err['code'] ?? $err['type'] ?? $err['status'] ?? '' ) ) : '';
			$message = $message !== '' ? $message : (string) ( $body['message'] ?? '' );
			if ( $code === 429 && class_exists( 'MMI_API_Throttler' ) ) {
				MMI_API_Throttler::penalize( 'ai_' . $slug, (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
			}
			self::log( 'warn', sprintf( '[AI] %s HTTP %d %s', $slug, $code, $type ) );

			if ( $code === 401 || $code === 403 || strpos( $type, 'authentication' ) !== false || stripos( $message, 'api key' ) !== false && $code === 400 ) {
				/* translators: %s: provider */
				$text = sprintf( __( '%s refused the API key. Check that it was copied whole and hasn\'t been deleted, then save it again.', 'mmi-shared' ), $name );
				return new WP_Error( 'mmi_ai_key', $text, array( 'stop' => true ) );
			}
			if ( $code === 402 || strpos( $type, 'insufficient_quota' ) !== false || stripos( $message, 'credit' ) !== false || stripos( $message, 'billing' ) !== false || stripos( $message, 'balance' ) !== false ) {
				/* translators: %s: provider */
				$text = sprintf( __( 'The %s account has no credit or billing set up for the API. Add it in the provider\'s billing settings; nothing was written.', 'mmi-shared' ), $name );
				return new WP_Error( 'mmi_ai_billing', $text, array( 'stop' => true ) );
			}
			if ( $code === 404 || strpos( $type, 'model_not_found' ) !== false ) {
				/* translators: 1: provider, 2: where AI is set up */
				return new WP_Error( 'mmi_ai_model', sprintf( __( '%1$s doesn\'t offer the chosen model to this key. Open %2$s and pick a model from the list.', 'mmi-shared' ), $name, self::where() ), array( 'stop' => true ) );
			}
			if ( $code === 429 || $code === 529 || $code >= 500 ) {
				/* translators: %s: provider */
				return new WP_Error( 'mmi_ai_busy', sprintf( __( '%s is busy or limiting requests right now. Try again in a minute.', 'mmi-shared' ), $name ), array( 'retry' => true ) );
			}
			/* translators: 1: provider, 2: HTTP status, 3: provider's message */
			return new WP_Error( 'mmi_ai_api', sprintf( __( '%1$s answered HTTP %2$d: %3$s', 'mmi-shared' ), $name, $code, wp_strip_all_tags( mb_substr( $message, 0, 300 ) ) ) );
		}

		/** The reply text and token counts from a decoded completion. */
		public static function read_reply( string $slug, array $body ): array {
			if ( self::PROVIDERS[ $slug ]['format'] === 'anthropic' ) {
				$text = '';
				foreach ( (array) ( $body['content'] ?? array() ) as $part ) {
					if ( ( $part['type'] ?? '' ) === 'text' ) {
						$text .= (string) $part['text'];
					}
				}
				return array( 'text' => $text, 'input' => (int) ( $body['usage']['input_tokens'] ?? 0 ), 'output' => (int) ( $body['usage']['output_tokens'] ?? 0 ) );
			}
			$content = $body['choices'][0]['message']['content'] ?? '';
			if ( is_array( $content ) ) { // some providers answer in parts
				$content = implode( '', array_map( static fn( $p ) => is_array( $p ) ? (string) ( $p['text'] ?? '' ) : (string) $p, $content ) );
			}
			return array( 'text' => (string) $content, 'input' => (int) ( $body['usage']['prompt_tokens'] ?? 0 ), 'output' => (int) ( $body['usage']['completion_tokens'] ?? 0 ) );
		}

		/**
		 * One completion with the chosen provider, counted against the daily cap.
		 *
		 * @param array|null $image  { mime, data (base64) }
		 * @param array|null $schema The answer's JSON schema: a plan must have one;
		 *                           API providers are asked in the prompt.
		 * @return string|WP_Error The reply text (the answer as JSON on a plan).
		 */
		public static function complete( string $system, string $user, ?array $image = null, string $purpose = '', ?array $schema = null ) {
			$slug = self::provider();
			if ( ! self::ready() ) {
				$off = self::on_subscription()
					? self::plan()::not_ready()
					/* translators: %s: where AI is set up */
					: sprintf( __( 'AI writing isn\'t set up: choose a provider, save its API key and pick a model on %s.', 'mmi-shared' ), self::where() );
				return new WP_Error( 'mmi_ai_off', $off, array( 'stop' => true ) );
			}
			if ( self::remaining_today() <= 0 ) {
				/* translators: 1: daily request cap, 2: where AI is set up */
				return new WP_Error( 'mmi_ai_cap', sprintf( __( 'Today\'s limit of %1$d AI requests is reached. It resets at midnight, or raise it on %2$s.', 'mmi-shared' ), self::daily_cap(), self::where() ), array( 'stop' => true ) );
			}
			if ( self::on_subscription() ) {
				return self::complete_subscription( $system, $user, $image, $purpose, $schema );
			}
			$p     = self::PROVIDERS[ $slug ];
			$model = self::model( $slug );
			$url   = $p['base'] . ( $p['format'] === 'anthropic' ? 'messages' : 'chat/completions' );
			$start = microtime( true );

			if ( class_exists( 'MMI_API_Throttler' ) ) {
				MMI_API_Throttler::throttle( 'ai_' . $slug, self::THROTTLE );
			}
			$response = wp_remote_post(
				$url,
				array(
					'timeout' => self::TIMEOUT,
					'headers' => self::headers( $slug, self::key( $slug ) ),
					'body'    => wp_json_encode( self::build_body( $slug, $model, $system, $user, $image ) ),
				)
			);
			$body = self::parse( $slug, $response );
			if ( is_wp_error( $body ) ) {
				// Only a request the provider took counts: one refused before it reached a model isn't billed.
				$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
				if ( $code >= 500 ) {
					self::record_usage( false, 0, 0 );
				}
				return $body;
			}
			$reply = self::read_reply( $slug, $body );
			self::record_usage( true, $reply['input'], $reply['output'] );
			self::remember( $model, $reply['input'], $reply['output'], null );
			self::log( 'info', sprintf( '[AI] %s %s %s: %d in, %d out tokens, %d ms', $slug, $model, $purpose, $reply['input'], $reply['output'], (int) ( ( microtime( true ) - $start ) * 1000 ) ) );

			if ( trim( $reply['text'] ) === '' ) {
				/* translators: %s: provider */
				return new WP_Error( 'mmi_ai_empty', sprintf( __( '%s sent back an empty answer. Try again, or choose another model.', 'mmi-shared' ), self::name( $slug ) ) );
			}
			return $reply['text'];
		}

		/** complete() on a plan: the answer comes back as JSON matching $schema. */
		private static function complete_subscription( string $system, string $user, ?array $image, string $purpose, ?array $schema ) {
			$schema = $schema ?? self::schema( array( 'text' ) );
			$start  = microtime( true );
			$plan   = self::plan();
			set_time_limit( MMI_AI_Claude_Code::TIMEOUT + 30 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- the CLI may take most of a minute
			$content = array( array( 'type' => 'text', 'text' => $user ) );
			if ( $image ) {
				array_unshift( $content, array( 'type' => 'image', 'source' => array( 'type' => 'base64', 'media_type' => $image['mime'], 'data' => $image['data'] ) ) );
			}
			$reply = $plan::complete_content( $system, $content, $schema );
			if ( is_wp_error( $reply ) ) {
				self::log( 'warn', sprintf( '[AI] %s plan %s: %s', self::provider(), $purpose, $reply->get_error_message() ) );
				return $reply;
			}
			self::record_usage( true, $reply['input'], $reply['output'] );
			self::remember( (string) ( $reply['model'] ?? '' ) !== '' ? (string) $reply['model'] : $plan::model(), $reply['input'], $reply['output'], $reply['usd'] ?? null );
			self::log( 'info', sprintf( '[AI] %s plan %s %s: %d in, %d out tokens, %d ms', self::provider(), $plan::model(), $purpose, $reply['input'], $reply['output'], (int) ( ( microtime( true ) - $start ) * 1000 ) ) );
			return isset( $reply['answer']['text'] ) && count( $reply['answer'] ) === 1 ? (string) $reply['answer']['text'] : (string) wp_json_encode( $reply['answer'] );
		}

		/**
		 * Whether a call can go now, and why not. Checks the provider is set up,
		 * today's cap, a plan paused for extra usage, and whatever the site adds
		 * (filter 'mmi_ai_preflight', e.g. a live check of the plan's usage).
		 * For batch callers that want to stop before starting work.
		 *
		 * @return array{ok:bool, reason:string}
		 */
		public static function preflight(): array {
			if ( ! self::ready() ) {
				/* translators: %s: where AI is set up */
				return array( 'ok' => false, 'reason' => sprintf( __( 'AI isn\'t set up: choose a provider on %s.', 'mmi-shared' ), self::where() ) );
			}
			if ( self::remaining_today() <= 0 ) {
				/* translators: %d: daily request cap */
				return array( 'ok' => false, 'reason' => sprintf( __( 'Today\'s limit of %d AI requests is reached.', 'mmi-shared' ), self::daily_cap() ) );
			}
			$plan = self::plan();
			if ( $plan !== '' && $plan::paused_at() ) {
				return array( 'ok' => false, 'reason' => __( 'Writing on the plan is paused for a day: a call was billed as extra usage.', 'mmi-shared' ) );
			}
			$r = apply_filters( 'mmi_ai_preflight', array( 'ok' => true, 'reason' => '' ) );
			return array( 'ok' => ! empty( $r['ok'] ), 'reason' => (string) ( $r['reason'] ?? '' ) );
		}

		/**
		 * One structured answer for callers that need more than complete(): several
		 * pictures in one question, a bigger model, more time, thinking (1.49.0).
		 * Counted against the same daily cap and usage as complete().
		 *
		 * @param array $args {
		 *     system     string  The instructions.
		 *     content    string|array  The question: text, or Messages API content blocks
		 *                       ( { type: text, text } and { type: image, source: { type: base64, media_type, data } } ).
		 *     schema     array   JSON schema of the answer (an object). Required.
		 *     purpose    string  Who asks, for logs and a site's call log.
		 *     model      string  On a plan: the model to use (alias or id). With an API key the AI settings' model is used.
		 *     timeout    int     Seconds. On a plan, longer than a web request allows only from WP-CLI.
		 *     thinking   bool    On a plan: leave thinking on (default off).
		 *     max_tokens int     With an API key: the answer's length limit (default MAX_TOKENS).
		 * }
		 * @return array|WP_Error { answer: array, input: int, output: int }
		 */
		public static function ask( array $args ) {
			$system  = (string) ( $args['system'] ?? '' );
			$schema  = (array) ( $args['schema'] ?? array() );
			$purpose = (string) ( $args['purpose'] ?? '' );
			$content = $args['content'] ?? '';
			$content = is_array( $content ) ? array_values( $content ) : array( array( 'type' => 'text', 'text' => (string) $content ) );
			if ( ! $schema ) {
				return new WP_Error( 'mmi_ai_schema', __( 'No answer shape was given.', 'mmi-shared' ) );
			}
			$pre = self::preflight();
			if ( ! $pre['ok'] ) {
				return new WP_Error( 'mmi_ai_off', $pre['reason'], array( 'stop' => true ) );
			}
			$slug    = self::provider();
			$timeout = max( 0, (int) ( $args['timeout'] ?? 0 ) );
			$start   = microtime( true );

			if ( self::on_subscription() ) {
				if ( $timeout > 0 ) {
					set_time_limit( $timeout + 30 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- the caller asked for the time
				}
				$plan = self::plan();
				$r    = $plan::complete_content( $system, $content, $schema, (string) ( $args['model'] ?? '' ), $timeout, ! empty( $args['thinking'] ), $purpose );
				if ( is_wp_error( $r ) ) {
					self::log( 'warn', sprintf( '[AI] %s plan %s: %s', $slug, $purpose, $r->get_error_message() ) );
					return $r;
				}
				self::record_usage( true, $r['input'], $r['output'] );
				self::remember( (string) ( $r['model'] ?? '' ) !== '' ? (string) $r['model'] : ( (string) ( $args['model'] ?? '' ) ?: $plan::model() ), $r['input'], $r['output'], $r['usd'] ?? null );
				self::log( 'info', sprintf( '[AI] %s plan %s %s: %d in, %d out tokens, %d ms', $slug, (string) ( $args['model'] ?? '' ), $purpose, $r['input'], $r['output'], (int) ( ( microtime( true ) - $start ) * 1000 ) ) );
				return $r;
			}

			$p      = self::PROVIDERS[ $slug ];
			$images = array_filter( $content, static fn( $b ) => ( $b['type'] ?? '' ) === 'image' );
			if ( $images && empty( $p['vision'] ) ) {
				/* translators: %s: provider */
				return new WP_Error( 'mmi_ai_no_vision', sprintf( __( '%s can\'t see pictures, and this question needs them. Choose another provider.', 'mmi-shared' ), self::name( $slug ) ), array( 'stop' => true ) );
			}
			$model  = self::model( $slug );
			$system = $system . "\n\nAnswer with one JSON object only, no other text, matching this JSON schema:\n" . wp_json_encode( $schema );
			if ( $p['format'] === 'anthropic' ) {
				$body = array( 'model' => $model, 'max_tokens' => (int) ( $args['max_tokens'] ?? self::MAX_TOKENS ), 'system' => $system, 'messages' => array( array( 'role' => 'user', 'content' => $content ) ) );
			} else {
				$parts = array();
				foreach ( $content as $b ) {
					if ( ( $b['type'] ?? '' ) === 'image' ) {
						$url     = 'data:' . $b['source']['media_type'] . ';base64,' . $b['source']['data'];
						$parts[] = array( 'type' => 'image_url', 'image_url' => ! empty( $p['image_string'] ) ? $url : array( 'url' => $url, 'detail' => 'low' ) );
					} else {
						$parts[] = array( 'type' => 'text', 'text' => (string) ( $b['text'] ?? '' ) );
					}
				}
				$body = array( 'model' => $model, 'messages' => array( array( 'role' => 'system', 'content' => $system ), array( 'role' => 'user', 'content' => $parts ) ) );
				$body[ $slug === 'openai' ? 'max_completion_tokens' : 'max_tokens' ] = (int) ( $args['max_tokens'] ?? self::MAX_TOKENS );
			}
			if ( class_exists( 'MMI_API_Throttler' ) ) {
				MMI_API_Throttler::throttle( 'ai_' . $slug, self::THROTTLE );
			}
			$response = wp_remote_post( $p['base'] . ( $p['format'] === 'anthropic' ? 'messages' : 'chat/completions' ), array( 'timeout' => max( self::TIMEOUT, $timeout ), 'headers' => self::headers( $slug, self::key( $slug ) ), 'body' => wp_json_encode( $body ) ) );
			$decoded  = self::parse( $slug, $response );
			if ( is_wp_error( $decoded ) ) {
				if ( ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) >= 500 ) {
					self::record_usage( false, 0, 0 );
				}
				return $decoded;
			}
			$reply = self::read_reply( $slug, $decoded );
			self::record_usage( true, $reply['input'], $reply['output'] );
			self::remember( $model, $reply['input'], $reply['output'], null );
			self::log( 'info', sprintf( '[AI] %s %s %s: %d in, %d out tokens, %d ms', $slug, $model, $purpose, $reply['input'], $reply['output'], (int) ( ( microtime( true ) - $start ) * 1000 ) ) );
			$answer = self::json_from( $reply['text'] );
			if ( ! $answer ) {
				/* translators: %s: provider */
				return new WP_Error( 'mmi_ai_format', sprintf( __( '%s\'s answer couldn\'t be read. Try again, or choose another model.', 'mmi-shared' ), self::name( $slug ) ) );
			}
			return array( 'answer' => $answer, 'input' => $reply['input'], 'output' => $reply['output'] );
		}

		/** A JSON schema for an answer of plain string fields, all required. */
		public static function schema( array $fields ): array {
			return array(
				'type'                 => 'object',
				'properties'           => array_fill_keys( $fields, array( 'type' => 'string' ) ),
				'required'             => array_values( $fields ),
				'additionalProperties' => false,
			);
		}

		/** The first JSON object in a reply (models sometimes wrap it in ``` fences or a sentence). */
		public static function json_from( string $reply ): array {
			$start = strpos( $reply, '{' );
			$end   = strrpos( $reply, '}' );
			if ( $start === false || $end === false || $end < $start ) {
				return array();
			}
			$json = json_decode( substr( $reply, $start, $end - $start + 1 ), true );
			return is_array( $json ) ? $json : array();
		}

		/** One plain line: no surrounding quotes, tags, line breaks or token braces. */
		public static function clean_line( string $text ): string {
			$text = wp_strip_all_tags( $text );
			$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
			$text = trim( $text, " \t\"'“”‘’`" );
			return str_replace( array( '{', '}' ), array( '(', ')' ), $text ); // braces would read as title tokens
		}

		/** Write to the integrations log when MMI_Logger is loaded; $level is debug|info|warn|error. */
		public static function log( string $level, string $message ): void {
			if ( class_exists( 'MMI_Logger' ) ) {
				MMI_Logger::$level( $message, array(), self::LOG_CATEGORY, 'MMI_AI' );
			}
		}
	}

endif;
