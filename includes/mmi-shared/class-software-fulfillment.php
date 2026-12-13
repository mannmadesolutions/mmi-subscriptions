<?php
/**
 * MMI_Software_Fulfillment
 *
 * Vendor-neutral core for delivering software licenses to a customer —
 * shared so each software-vendor integration (mmi-xchange-integration today,
 * SkuPort/Plugivery later) and each marketplace (mmi-reverb-integration) can
 * plug into one model without depending on each other.
 *
 * Three concerns, one owner each:
 *
 *  1. Providers — a vendor integration registers how to recognize its own
 *     line items (register_provider()). Nothing here knows how to buy from a
 *     vendor; the provider's own plugin does that and reports back through
 *     record_placement()/record_fulfillment().
 *  2. Per-line-item records — ITEM_META on each WC_Order_Item_Product:
 *     'placed' once a vendor PO was bought for it, 'fulfilled' once the
 *     customer was emailed. 'placed' is what stops a second purchase when an
 *     admin placed a PO and then closed the email step without sending.
 *  3. Customer grouping + one email — customer_key() is how separate orders
 *     (a Reverb buyer's two checkouts, or two mannmade.us orders a day apart)
 *     are recognized as one customer; render_bundle_email()/send_bundle_email()
 *     deliver every pending title in a single message.
 *
 * customer_key() precedence: linked WC customer account, then a real
 * (non-marketplace-relay) billing email, then the
 * 'mmi_software_fulfillment_customer_key' filter (mmi-reverb-integration
 * keys still-relayed orders by Reverb buyer ID), else the order alone.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

if ( ! class_exists( 'MMI_Software_Fulfillment', false ) ) {

	class MMI_Software_Fulfillment {

		const ITEM_META        = '_mmi_sw_fulfillment';
		const EMAIL_LOG_META   = '_mmi_sw_bundle_email_log';
		const MAX_EMAIL_LOG    = 10;
		const STATUS_PLACED    = 'placed';
		const STATUS_FULFILLED = 'fulfilled';

		/**
		 * @var array<string, array{label:string, resolve_sku:callable}>
		 */
		private static array $providers = array();

		/**
		 * @param string $key    Stable identifier, e.g. 'xchange'.
		 * @param array  $config {
		 *     @type string   $label       e.g. 'XChange'.
		 *     @type callable $resolve_sku function( int $product_id ): string — this
		 *                                 provider's own SKU for the product, or '' if
		 *                                 the provider doesn't sell it.
		 * }
		 */
		public static function register_provider( string $key, array $config ): void {
			self::$providers[ $key ] = array(
				'label'       => (string) ( $config['label'] ?? $key ),
				'resolve_sku' => $config['resolve_sku'] ?? null,
			);
		}

		/** True when a supplier plugin has registered this provider key. */
		public static function has_provider( string $key ): bool {
			return isset( self::$providers[ $key ] );
		}

		/**
		 * First registered provider that sells this line item's product.
		 *
		 * @return array{provider:string, sku:string}|null
		 */
		public static function resolve_item( \WC_Order_Item_Product $item ): ?array {
			// Variation first — a variation can carry its own vendor SKU,
			// falling back to the parent's.
			$candidates = array_filter( array( (int) $item->get_variation_id(), (int) $item->get_product_id() ) );
			foreach ( self::$providers as $key => $provider ) {
				if ( ! is_callable( $provider['resolve_sku'] ) ) {
					continue;
				}
				foreach ( $candidates as $product_id ) {
					$sku = (string) $provider['resolve_sku']( $product_id );
					if ( $sku !== '' ) {
						return array( 'provider' => $key, 'sku' => $sku );
					}
				}
			}
			return null;
		}

		/* ── Customer grouping ─────────────────────────────────────────────── */

		/**
		 * Which orders count as the same customer: 'c:<id>' for an account,
		 * else 'e:<email>' for a guest's real address, else 'o:<order id>' (a
		 * relayed marketplace address names no one), which the
		 * 'mmi_software_fulfillment_customer_key' filter can replace.
		 */
		public static function customer_key( \WC_Order $order ): string {
			if ( $order->get_customer_id() > 0 ) {
				return 'c:' . $order->get_customer_id();
			}

			$email      = strtolower( trim( $order->get_billing_email() ) );
			$is_relayed = class_exists( 'MMI_Guest_Customer_Converter' )
				&& MMI_Guest_Customer_Converter::looks_like_relay_email( $email );
			if ( $email !== '' && ! $is_relayed ) {
				return 'e:' . $email;
			}

			return (string) apply_filters( 'mmi_software_fulfillment_customer_key', 'o:' . $order->get_id(), $order );
		}

		/* ── Per-line-item records ─────────────────────────────────────────── */

		/**
		 * @return array{status:string, provider:string, sku:string, po_number:string, license_key:string, download_url:string, support_url:string, placed_at:string, fulfilled_at:string}|null
		 */
		public static function get_record( \WC_Order_Item_Product $item ): ?array {
			$record = $item->get_meta( self::ITEM_META, true );
			return is_array( $record ) && ! empty( $record['status'] ) ? $record : null;
		}

		/**
		 * The line item on $order this provider SKU belongs to, if any.
		 */
		public static function find_item( \WC_Order $order, string $sku ): ?\WC_Order_Item_Product {
			foreach ( $order->get_items() as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$resolved = self::resolve_item( $item );
				if ( $resolved !== null && $resolved['sku'] === $sku ) {
					return $item;
				}
			}
			return null;
		}

		/**
		 * A vendor PO was bought for this item — written the moment the
		 * purchase succeeds, before any email, so a later "Fulfill" click
		 * reuses this PO instead of buying again.
		 */
		public static function record_placement( int $order_id, string $sku, string $po_number, array $extra = array() ): bool {
			return self::write_record( $order_id, $sku, self::STATUS_PLACED, array_merge( $extra, array(
				'po_number' => $po_number,
				'placed_at' => current_time( 'mysql' ),
			) ) );
		}

		/**
		 * The customer has been sent this item's license.
		 */
		public static function record_fulfillment( int $order_id, string $sku, array $data ): bool {
			return self::write_record( $order_id, $sku, self::STATUS_FULFILLED, array_merge( $data, array(
				'fulfilled_at' => current_time( 'mysql' ),
			) ) );
		}

		/**
		 * Merges $data (allowed fields only) into the record on the line item
		 * this SKU belongs to and sets its status. False when the order or the
		 * line item can't be found.
		 */
		private static function write_record( int $order_id, string $sku, string $status, array $data ): bool {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return false;
			}
			$item = self::find_item( $order, $sku );
			if ( ! $item ) {
				return false;
			}

			$resolved = self::resolve_item( $item );
			$existing = self::get_record( $item ) ?? array();
			$allowed  = array( 'po_number', 'license_key', 'download_url', 'support_url', 'placed_at', 'fulfilled_at' );

			$record = array_merge(
				$existing,
				array_intersect_key( array_map( 'strval', $data ), array_flip( $allowed ) ),
				array(
					'status'   => $status,
					'provider' => $resolved['provider'] ?? '',
					'sku'      => $sku,
				)
			);

			$item->update_meta_data( self::ITEM_META, $record );
			$item->save();
			return true;
		}

		/* ── One email for every pending title ─────────────────────────────── */

		/**
		 * The license email, laid out like the store's WooCommerce order emails
		 * and wrapped in their header and footer (MMI_Email_Templates::
		 * render_store_email()): a greeting, who to ask for help, then one
		 * product row per license, as in WooCommerce's order summary, with its
		 * key, download and the maker's support button. Internal references
		 * (the distributor's PO, its vendor name) are never shown.
		 *
		 * @param array $args {
		 *     @type string $customer_name
		 *     @type array  $items list of {
		 *         name, logo_url?, product_url?, sku?,
		 *         price? (as the order shows it, "$179.00"), price_was? (struck through when on sale),
		 *         brand_name?, brand_logo_url?, brand_url? (the brand's archive), brand_support_url?,
		 *         license_key? (one code per line; "Serial Number: X" shows as label + code),
		 *         instructions? (the maker's own steps, shown as body text),
		 *         download_url?, support_url? (the distributor's; used when there is no brand_support_url),
		 *         order_number?,
		 *         downloads? list of {label, url} — one button per platform
		 *                    (e.g. SkuPort's separate OSX/Windows links);
		 *                    takes precedence over the single download_url
		 *     }
		 * }
		 * @return string HTML body, or '' if the shared email template class is unavailable.
		 */
		public static function render_bundle_email( array $args ): string {
			if ( ! class_exists( 'MMI_Email_Templates' ) ) {
				return '';
			}

			$items = array_values( array_filter( (array) ( $args['items'] ?? array() ), 'is_array' ) );
			$first = trim( (string) ( $args['customer_name'] ?? '' ) );

			// Email clients need inline styles; there is no stylesheet to put these in.
			// The store's own WooCommerce email colors, as its order emails use.
			$accent = (string) get_option( 'woocommerce_email_base_color', '#720eec' );
			$c      = array(
				'accent'      => $accent,
				'on_accent'   => function_exists( 'wc_hex_is_light' ) && wc_hex_is_light( $accent ) ? '#000000' : '#ffffff',
				'muted'       => get_option( 'woocommerce_email_footer_text_color', '#767676' ),
				'wash'        => MMI_Email_Templates::tint( $accent, 0.95 ),
				'edge'        => MMI_Email_Templates::tint( $accent, 0.78 ),
			);

			$count  = count( $items );
			$brands = array_values( array_unique( array_filter( array_map( static fn( $i ) => trim( (string) ( $i['brand_name'] ?? '' ) ), $items ) ) ) );
			$orders = array_values( array_unique( array_filter( array_map( static fn( $i ) => trim( (string) ( $i['order_number'] ?? '' ) ), $items ) ) ) );

			$intro = '<p>' . ( $first !== ''
				/* translators: %s: customer's first name */
				? esc_html( sprintf( __( 'Hi %s,', 'mmi-shared' ), $first ) )
				: esc_html__( 'Hi,', 'mmi-shared' ) ) . '</p>';
			$intro .= '<p>' . ( $count === 1
				? sprintf(
					/* translators: %s: product name */
					esc_html__( 'Your license for %s is ready. Your license key and download link are below.', 'mmi-shared' ),
					'<strong>' . esc_html( (string) ( $items[0]['name'] ?? '' ) ) . '</strong>'
				)
				: esc_html( sprintf(
					/* translators: %d: number of products */
					__( 'Your licenses for the %d products you bought are ready. Each one\'s license key and download link are below.', 'mmi-shared' ),
					$count
				) ) ) . '</p>';
			// Who to ask for installation and activation help, before anything
			// else: a reply to this email reaches the store, which can't answer it.
			$intro .= '<p>' . esc_html( count( $brands ) === 1
				? sprintf(
					/* translators: %s: brand name */
					_n( '%1$s makes and supports this product. For help installing or activating it, use the support button below: %1$s can answer those questions, and a reply to this email can\'t.', '%1$s makes and supports these products. For help installing or activating one, use the support button under it: %1$s can answer those questions, and a reply to this email can\'t.', $count, 'mmi-shared' ),
					$brands[0]
				)
				: __( 'Each product is made and supported by its maker. For help installing or activating one, use the support button under it: the maker can answer those questions, and a reply to this email can\'t.', 'mmi-shared' )
			) . '</p>';

			$heading_span = count( $orders ) === 1
				/* translators: %s: order number */
				? '<span>' . esc_html( sprintf( __( 'Order #%s', 'mmi-shared' ), $orders[0] ) ) . '</span>'
				: '';

			$cards = '';
			foreach ( $items as $i => $item ) {
				$cards .= ( $i > 0 ? '<div class="hr hr-top"></div>' : '' ) . self::render_item_card( $item, $c );
			}

			$body = '<div class="email-introduction">' . $intro . '</div>'
				. '<h2 class="email-order-detail-heading">' . esc_html( _n( 'Your license', 'Your licenses', $count, 'mmi-shared' ) ) . $heading_span . '</h2>'
				. $cards;

			return MMI_Email_Templates::render_store_email(
				_n( 'Your license is ready', 'Your licenses are ready', $count, 'mmi-shared' ),
				$body
			);
		}

		/**
		 * A license string split into what it is and the code itself:
		 * "Overloud THU … - Serial Number: UGHF-K30C" → ["Serial Number",
		 * "UGHF-K30C"]. A line with no such label stays whole.
		 *
		 * @return array{0:string,1:string} label ('' when none), value
		 */
		private static function license_parts( string $line ): array {
			if ( preg_match( '/(?:^|[-–—]\s*)([A-Za-z][A-Za-z ]{1,40}?(?:number|code|key|serial|link|id))\s*:\s*(\S.*)$/i', $line, $m ) ) {
				return array( trim( $m[1] ), trim( $m[2] ) );
			}
			return array( '', trim( $line ) );
		}

		/** One product: WooCommerce's order-summary row, then its key, steps and buttons. */
		private static function render_item_card( array $item, array $c ): string {
			$name       = trim( (string) ( $item['name'] ?? '' ) );
			$logo       = trim( (string) ( $item['logo_url'] ?? '' ) );
			$url        = trim( (string) ( $item['product_url'] ?? '' ) );
			$sku        = trim( (string) ( $item['sku'] ?? '' ) );
			$price      = trim( (string) ( $item['price'] ?? '' ) );
			$price_was  = trim( (string) ( $item['price_was'] ?? '' ) );
			$brand      = trim( (string) ( $item['brand_name'] ?? '' ) );
			$brand_logo = trim( (string) ( $item['brand_logo_url'] ?? '' ) );
			$brand_url  = trim( (string) ( $item['brand_url'] ?? '' ) );
			$license    = trim( (string) ( $item['license_key'] ?? '' ) );
			$notes      = trim( (string) ( $item['instructions'] ?? '' ) );
			$download   = trim( (string) ( $item['download_url'] ?? '' ) );
			// The brand's own support page; the distributor's link only when the brand has none.
			$brand_help = trim( (string) ( $item['brand_support_url'] ?? '' ) );
			$support    = $brand_help ?: trim( (string) ( $item['support_url'] ?? '' ) );
			$downloads  = array_values( array_filter(
				(array) ( $item['downloads'] ?? array() ),
				static fn( $d ) => is_array( $d ) && trim( (string) ( $d['url'] ?? '' ) ) !== ''
			) );
			if ( ! $downloads && $download !== '' ) {
				$downloads = array( array( 'label' => '', 'url' => $download ) );
			}

			$wrap_link = static fn( string $href, string $inner ): string => $href !== ''
				? '<a href="' . esc_url( $href ) . '" style="text-decoration:none;">' . $inner . '</a>'
				: $inner;

			// The picture and name open the product's page on the store that sold it.
			$thumb = $logo !== ''
				? '<td class="email-order-item-thumbnail" style="width:72px;">' . $wrap_link( $url, '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $name ) . '" width="48" style="width:48px;">' ) . '</td>'
				: '';

			$meta = array();
			if ( $sku !== '' ) {
				/* translators: %s: product SKU */
				$meta[] = esc_html( sprintf( __( 'SKU %s', 'mmi-shared' ), $sku ) );
			}
			// The brand's logo opens its page on the store, with every product it makes.
			if ( $brand !== '' ) {
				$mark   = $brand_logo !== ''
					? '<img src="' . esc_url( $brand_logo ) . '" alt="' . esc_attr( $brand ) . '" height="32" style="height:32px;width:auto;margin:6px 0 0;">'
					: esc_html( $brand );
				$meta[] = $wrap_link( $brand_url, $mark );
			}

			$price_html = $price !== ''
				? ( $price_was !== '' ? '<span style="text-decoration:line-through;opacity:.6;">' . esc_html( $price_was ) . '</span> ' : '' ) . esc_html( $price )
				: '';

			$row = '<table class="email-order-details" role="presentation" cellspacing="0" cellpadding="0" width="100%"><tr class="order_item">'
				. '<td class="td font-family text-align-left" style="vertical-align:middle;word-wrap:break-word;">'
				. '<table class="order-item-data" role="presentation"><tr>' . $thumb
				. '<td><h3 class="wc-product-name" style="font-size:inherit;font-weight:inherit;">' . $wrap_link( $url, esc_html( $name ) ) . '</h3>'
				. ( $meta ? '<div class="email-order-item-meta">' . implode( '<br>', $meta ) . '</div>' : '' )
				. '</td></tr></table></td>'
				. ( $price_html !== '' ? '<td class="td font-family text-align-right" style="vertical-align:middle;text-align:right;white-space:nowrap;">' . $price_html . '</td>' : '' )
				. '</tr></table>';

			// Each license line: its label small, the code alone in the box; a
			// link (an authorization URL) as a link.
			$codes = '';
			foreach ( array_filter( array_map( 'trim', preg_split( '/\R/', $license ) ) ) as $line ) {
				[ $label, $value ] = self::license_parts( $line );
				$value_html = preg_match( '~^https?://\S+$~i', $value )
					? '<a href="' . esc_url( $value ) . '" style="word-break:break-all;">' . esc_html( $value ) . '</a>'
					: esc_html( $value );
				$codes .= '<p style="margin:20px 0 6px;font-size:12px;line-height:1.4;color:' . esc_attr( $c['muted'] ) . ';text-transform:uppercase;letter-spacing:.06em;">' . esc_html( $label !== '' ? $label : __( 'License Key', 'mmi-shared' ) ) . '</p>'
					. '<p style="margin:0;font-family:SFMono-Regular,Consolas,Menlo,monospace;font-size:16px;font-weight:500;letter-spacing:.03em;line-height:1.5;background:' . esc_attr( $c['wash'] ) . ';border:1px solid ' . esc_attr( $c['edge'] ) . ';border-radius:4px;padding:12px 16px;word-break:break-all;">' . $value_html . '</p>';
			}

			// The maker's own instructions: body text, its addresses clickable.
			$notes_html = $notes !== ''
				? '<p style="margin:16px 0 0;">' . nl2br( make_clickable( esc_html( $notes ) ) ) . '</p>'
				: '';

			// WooCommerce's own button (templates/emails/email-button.php), filled and outlined.
			$button = static fn( string $href, string $text, bool $filled ): string => '<a href="' . esc_url( $href ) . '" style="display:inline-block;margin:0 8px 8px 0;padding:14px 28px;border-radius:4px;font-weight:bold;font-size:15px;text-decoration:none;'
				. ( $filled
					? 'background-color:' . esc_attr( $c['accent'] ) . ';color:' . esc_attr( $c['on_accent'] ) . ';border:1px solid ' . esc_attr( $c['accent'] ) . ';'
					: 'background-color:transparent;color:' . esc_attr( $c['accent'] ) . ';border:1px solid ' . esc_attr( $c['accent'] ) . ';' )
				. '">' . esc_html( $text ) . '</a>';

			$buttons = '';
			foreach ( $downloads as $d ) {
				$label    = trim( (string) ( $d['label'] ?? '' ) );
				$buttons .= $button( (string) $d['url'], $label !== ''
					/* translators: %s: platform, e.g. "OSX" */
					? sprintf( __( 'Download (%s)', 'mmi-shared' ), $label )
					: __( 'Download', 'mmi-shared' ), true );
			}
			if ( $support !== '' ) {
				// Named for the brand only when the link is the brand's own page.
				$buttons .= $button( $support, $brand !== '' && $brand_help !== ''
					/* translators: %s: brand name */
					? sprintf( __( 'Contact %s support', 'mmi-shared' ), $brand )
					: __( 'Product support', 'mmi-shared' ), false );
			}

			return $row . $codes . $notes_html . ( $buttons !== '' ? '<p style="margin:24px 0 0;">' . $buttons . '</p>' : '' );
		}

		/**
		 * Renders and sends one email covering every item, and appends the
		 * attempt to each involved order's EMAIL_LOG_META.
		 *
		 * @param int[] $order_ids Orders the items belong to (history is written to each).
		 * @return array{success:bool, message:string}
		 */
		public static function send_bundle_email( string $to, string $customer_name, array $items, array $order_ids, bool $is_test = false ): array {
			if ( ! is_email( $to ) ) {
				return array( 'success' => false, 'message' => __( 'Not a valid email address.', 'mmi-shared' ) );
			}

			$body = self::render_bundle_email( array( 'customer_name' => $customer_name, 'items' => $items ) );
			if ( $body === '' ) {
				return array( 'success' => false, 'message' => __( 'Email templates are unavailable.', 'mmi-shared' ) );
			}

			$count   = count( $items );
			$subject = $count === 1
				? sprintf(
					/* translators: 1: product name, 2: site name */
					__( 'Your %1$s license is ready — %2$s', 'mmi-shared' ),
					(string) ( $items[0]['name'] ?? '' ),
					get_bloginfo( 'name' )
				)
				: sprintf(
					/* translators: 1: number of products, 2: site name */
					__( 'Your %1$d software licenses are ready — %2$s', 'mmi-shared' ),
					$count,
					get_bloginfo( 'name' )
				);
			if ( $is_test ) {
				$subject = '[TEST] ' . $subject;
			}

			$headers     = array( 'Content-Type: text/html; charset=UTF-8' );
			$admin_email = get_option( 'admin_email' );
			if ( ! $is_test && is_email( $admin_email ) && strcasecmp( $admin_email, $to ) !== 0 ) {
				$headers[] = 'Cc: ' . $admin_email;
			}

			$sent   = wp_mail( $to, $subject, $body, $headers );
			$result = $sent
				? array( 'success' => true, 'message' => __( 'Email sent.', 'mmi-shared' ) )
				: array( 'success' => false, 'message' => __( "wp_mail() reported failure — check the site's mail configuration.", 'mmi-shared' ) );

			if ( ! $is_test ) {
				foreach ( array_unique( array_map( 'intval', $order_ids ) ) as $order_id ) {
					self::append_email_log( $order_id, $to, $count, $result );
				}
			}

			// Log files are plain text on disk — the recipient is masked there;
			// the full address stays in the order's own EMAIL_LOG_META.
			$masked_to = self::mask_email( $to );
			if ( class_exists( 'MMI_Logger' ) ) {
				$sent
					? MMI_Logger::info( "Software bundle email sent to {$masked_to}", array( 'items' => $count, 'orders' => $order_ids, 'test' => $is_test ), 'general', 'MMI_Software_Fulfillment' )
					: MMI_Logger::warn( "Software bundle email failed to send to {$masked_to}", array( 'orders' => $order_ids ), 'general', 'MMI_Software_Fulfillment' );
			}

			if ( class_exists( 'MMI_Audit_Log' ) ) {
				MMI_Audit_Log::record( 'mmi-shared', 'fulfillment.email_send', array(
					'object_type' => 'order',
					'object_id'   => implode( ',', array_unique( array_map( 'intval', $order_ids ) ) ),
					'outcome'     => $sent ? 'success' : 'failure',
					'details'     => array(
						'recipient' => $masked_to,
						'items'     => $count,
						'test'      => $is_test,
					),
				) );
			}

			return $result;
		}

		/** "jane.doe@example.com" → "j***@example.com" for logs. */
		private static function mask_email( string $email ): string {
			$at = strrpos( $email, '@' );
			if ( false === $at || 0 === $at ) {
				return '***';
			}
			return substr( $email, 0, 1 ) . '***' . substr( $email, $at );
		}

		/**
		 * @return array<int, array{sent_at:string, to:string, items:int, success:bool, message:string}>
		 */
		public static function get_email_log( int $order_id ): array {
			$order = wc_get_order( $order_id );
			$log   = $order ? $order->get_meta( self::EMAIL_LOG_META, true ) : array();
			return is_array( $log ) ? $log : array();
		}

		/** Adds one send attempt to the order's email log, keeping the last MAX_EMAIL_LOG. */
		private static function append_email_log( int $order_id, string $to, int $items, array $result ): void {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return;
			}
			$log   = self::get_email_log( $order_id );
			$log[] = array(
				'sent_at' => current_time( 'mysql' ),
				'to'      => $to,
				'items'   => $items,
				'success' => (bool) $result['success'],
				'message' => (string) $result['message'],
			);
			$order->update_meta_data( self::EMAIL_LOG_META, array_slice( $log, -self::MAX_EMAIL_LOG ) );
			$order->save();
		}
	}
}
