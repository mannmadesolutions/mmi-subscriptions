<?php
/**
 * Cross-plugin feature catalog — every feature one MMI plugin adds to another.
 *
 * Single source for the locked-feature hover text, the "Works with" strip on
 * each plugin's page, and mmi-admin/docs/cross-plugin-features.md. Read by
 * MMI_Feature_Gate::features(). Add an entry in the same change that adds a
 * cross-plugin feature (AGENTS.md › Gated Feature Disclosure).
 *
 * Keys:
 *   provider   Slug of the plugin that must be active for the feature to work.
 *   consumers  Slugs of the plugins whose screens show it, or
 *              '<slug>:<module>' for one module's screens (mmi-distributors
 *              has one page per distributor: 'mmi-distributors:xchange').
 *   title      Short name, shown on the tooltip's first line.
 *   pitch      One sentence, what the customer gets. Plain words, no hype.
 *   owns       For a 'ui' entry: the provider's records the feature works on (Reverb
 *              orders, supplier feeds, card transactions). A lock is only allowed for
 *              a feature on records a sibling owns (standalone-plugins.md, No Plugin
 *              Needs Another To Do Its Job). 'debt' names the fix for an entry that
 *              breaks this; mmi-audit lock-without-owner fails an entry with neither.
 *   kind       'ui' (something on screen is greyed) or 'background' (no screen
 *              element; listed in the "Works with" strip only).
 *   status     'live' or 'planned'. Planned entries are documentation only and
 *              never rendered.
 *
 * mmi-admin is never a provider here: it is site-only and not sold.
 *
 * @package MannMade\SharedLib
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'MMI_SHARED_LIB_STANDALONE_TEST' ) ) {
	exit;
}

return array(

	/* ── Provider: mmi-reverb-integration ────── */
	'reverb.order_source'   => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-distributors:xchange' ),
		'title'     => 'Reverb orders',
		'pitch'     => 'Marks every order that came from Reverb and links straight to it on Reverb.',
		'owns'      => 'Reverb orders',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'reverb.closeout'       => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-distributors:xchange' ),
		'title'     => 'Reverb close-out',
		'pitch'     => 'After the license email goes out, messages the buyer on Reverb and marks the order shipped.',
		'owns'      => 'Reverb orders',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'reverb.email_request'  => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-distributors:xchange' ),
		'title'     => 'Delivery email for Reverb orders',
		'pitch'     => 'Gets the email a paid Reverb software order should be registered to, so the license reaches its buyer.',
		'owns'      => 'Reverb orders',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'reverb.order_fees'     => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-distributors:xchange' ),
		'title'     => 'Reverb fees in margins',
		'pitch'     => 'Takes Reverb\'s selling and payment fees out of each order, so the margin shown is the real payout.',
		'owns'      => 'Reverb orders',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'reverb.buyer_grouping' => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-distributors:xchange' ),
		'title'     => 'One buyer, one delivery',
		'pitch'     => 'Groups a Reverb buyer\'s separate orders so they are fulfilled together with one email.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'reverb.competitors'    => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-google-services' ),
		'title'     => 'Reverb competitors',
		'pitch'     => 'Lists the Reverb shops selling what you sell and how often they undercut your price.',
		'owns'      => 'Reverb listings and sales',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'reverb.cogs_backfill'  => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-distributors:xchange' ),
		'title'     => 'Costs on Reverb orders',
		'pitch'     => 'Writes XChange purchase costs onto past Reverb orders, for real profit per sale.',
		'owns'      => 'Reverb orders',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'reverb.stock_push'     => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-data-pipeline' ),
		'title'     => 'Stock to Reverb',
		'pitch'     => 'Sends stock changes from Catalog Maintenance to your Reverb listings as they happen.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'reverb.sales_events'   => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'Campaigns in Reverb sales',
		'pitch'     => 'Puts a campaign\'s live listings into a Reverb sale, priced so the sale lands on your store price.',
		'owns'      => 'Data Pipeline campaigns',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'reverb.cc_match'       => array(
		'provider'  => 'mmi-reverb-integration',
		'consumers' => array( 'mmi-accounting' ),
		'title'     => 'Match card charges to Reverb orders',
		'pitch'     => 'Matches card and bank charges to Reverb orders and records them as order costs.',
		'owns'      => 'Reverb orders and their costs',
		'kind'      => 'ui',
		'status'    => 'live',
	),

	/* ── Provider: mmi-distributors (XChange module) ────── */
	'xchange.listing_margin'   => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'Cost and margin per listing',
		'pitch'     => 'Shows each Reverb listing\'s XChange cost, profit and margin on the Products tab.',
		'owns'      => 'XChange order costs and prices',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'xchange.software_delivery' => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'One-click software delivery',
		'pitch'     => 'Buys the license from XChange, emails it to the buyer and closes the Reverb order in one click.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'xchange.auto_cogs'        => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'Automatic order costs',
		'pitch'     => 'Records the XChange cost on every Reverb order as it is imported.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'xchange.web_assets'       => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-data-pipeline' ),
		'title'     => 'XChange web assets',
		'pitch'     => 'Adds XChange\'s product images, long descriptions and system requirements to your imports.',
		'owns'      => 'XChange web assets',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'xchange.field_presets'    => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-data-pipeline' ),
		'title'     => 'XChange import presets',
		'pitch'     => 'Three ready-made Field Mapping presets for XChange products, prices and stock.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'xchange.credentials'      => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-data-pipeline' ),
		'title'     => 'One set of XChange credentials',
		'pitch'     => 'Feed fetches use the credentials saved in MMI Distributors, so they are entered once.',
		'kind'      => 'background',
		'status'    => 'live',
	),

	'distributors.brand_support' => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-data-pipeline' ),
		'title'     => 'Brand support page',
		'pitch'     => 'Saves the maker\'s own support page with a new brand, so license emails send customers to the people who built the product.',
		'owns'      => 'Brand support pages',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'distributors.feeds' => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-data-pipeline' ),
		'title'     => 'Distributor feeds',
		'pitch'     => 'Connects XChange, SkuPort, Plugivery and JDS and sends their products, prices and stock here as data sources.',
		'owns'      => 'Distributor connections',
		'kind'      => 'ui',
		'status'    => 'live',
	),

	/* ── Provider: mmi-data-pipeline ────── */
	'pipeline.distributor_feeds' => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-distributors:xchange', 'mmi-distributors:skuport', 'mmi-distributors:plugivery', 'mmi-distributors:jds' ),
		'title'     => 'Import distributor products',
		'pitch'     => 'Takes the distributor\'s feed as a data source and imports its products, prices and stock on your schedule.',
		'owns'      => 'Data sources and imports',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'pipeline.source_filter' => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'Filter by supplier data',
		'pitch'     => 'Filters products by any field in your supplier feeds, such as vendor, format or promotion.',
		'owns'      => 'Supplier feed fields',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'pipeline.catalog'       => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-distributors:xchange', 'mmi-distributors:skuport', 'mmi-distributors:plugivery' ),
		'title'     => 'Supplier catalog browser',
		'pitch'     => 'Fetches the supplier\'s full catalog on a schedule and lets you browse, filter and compare it here.',
		'owns'      => '',
		'debt'      => 'Phase 3: Distributors fetches its own feeds (ADR-0016)',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'pipeline.feed_counts'   => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-distributors:xchange' ),
		'title'     => 'Catalog counts',
		'pitch'     => 'Shows how many products and images each vendor has in the feed.',
		'owns'      => '',
		'debt'      => 'Phase 3: Distributors fetches its own feeds (ADR-0016)',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'pipeline.merchant_fix'  => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-google-services' ),
		'title'     => 'Fix product data at the source',
		'pitch'     => 'Links each Merchant Center data problem to the import field mapping that fixes it for good.',
		'owns'      => 'Data Pipeline field mappings',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'pipeline.po_sizes'      => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-po' ),
		'title'     => 'Sizes from supplier feeds',
		'pitch'     => 'Fills missing weights and box sizes on purchase orders from your supplier feeds.',
		'kind'      => 'background',
		'status'    => 'live',
	),

	/* ── Provider: mmi-accounting ────── */
	'accounting.transactions' => array(
		'provider'  => 'mmi-accounting',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'Card and bank transactions',
		'pitch'     => 'Imports card and bank transactions and matches them to orders, for profit you can reconcile.',
		'owns'      => 'Card and bank transactions',
		'kind'      => 'ui',
		'status'    => 'live',
	),

	/* ── Provider: mmi-po ────── */
	'po.shipstation' => array(
		'provider'  => 'mmi-po',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'ShipStation tracking and label costs',
		'pitch'     => 'Sends ShipStation tracking to Reverb automatically and counts each label\'s cost in the order\'s margin.',
		'owns'      => '',
		'debt'      => 'MMI-planned-improvements.md: Plugins that still need a sibling (ShipStation connection)',
		'kind'      => 'ui',
		'status'    => 'live',
	),

	/* ── Provider: mmi-google-services ────── */




	'google.missing_views'   => array(
		'provider'  => 'mmi-google-services',
		'consumers' => array( 'mmi-seo' ),
		'title'     => 'Missing pages visitors opened',
		'pitch'     => 'Adds the missing pages people opened in the last 28 days, read from Google Analytics, to Addresses to fix.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'google.site_standing'  => array(
		'provider'  => 'mmi-google-services',
		'consumers' => array( 'mmi-seo' ),
		'title'     => 'Rival sites\' links in Who ranks above you',
		'pitch'     => 'Shows how many sites link to each site that ranks above you, from the backlink map in Google Services.',
		'kind'      => 'background',
		'status'    => 'live',
	),

	/* ── Provider: mmi-seo ────── */
	'seo.address_check' => array(
		'provider'  => 'mmi-seo',
		'consumers' => array( 'mmi-google-services' ),
		'title'     => 'Check and fix broken addresses',
		'pitch'     => 'Opens every page Google reports as broken, says why, and suggests the page to redirect to.',
		'owns'      => 'Addresses to fix and their checks',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'seo.plan_ideas' => array(
		'provider'  => 'mmi-seo',
		'consumers' => array( 'mmi-google-services' ),
		'title'     => 'Content and pages to merge in the Plan',
		'pitch'     => 'Adds searches no page of yours answers, pages with the same name and pages that compete for one search to your growth plan.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'seo.product_schema' => array(
		'provider'  => 'mmi-seo',
		'consumers' => array( 'mmi-google-services' ),
		'title'     => 'One product schema',
		'pitch'     => 'Merchant data is added to MMI SEO\'s product schema, so each page has one complete Product entry.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'seo.ai_speed_advice' => array(
		'provider'  => 'mmi-seo',
		'consumers' => array( 'mmi-google-services' ),
		'title'     => 'Ask AI about a PageSpeed finding',
		'pitch'     => 'Reads your pages\' PageSpeed evidence with the AI set up in MMI SEO and proposes fixes you can try before turning them on.',
		'owns'      => '',
		'debt'      => 'MMI-planned-improvements.md: Plugins that still need a sibling (AI settings)',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'seo.ai_rules_advice' => array(
		'provider'  => 'mmi-seo',
		'consumers' => array( 'mmi-google-services' ),
		'title'     => 'AI suggestions for Cloudflare rules',
		'pitch'     => 'Reads your Cloudflare rules and scraper networks with the AI set up in MMI SEO and suggests network changes you apply with one click.',
		'owns'      => '',
		'debt'      => 'MMI-planned-improvements.md: Plugins that still need a sibling (AI settings)',
		'kind'      => 'ui',
		'status'    => 'live',
	),

	/* ── Planned (documentation only, never rendered) ────── */
	'seo.registry_schema'      => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-seo' ),
		'title'     => 'Product specs in schema',
		'pitch'     => 'Adds GTIN, MPN, operating system and other product specs to product schema.',
		'kind'      => 'background',
		'status'    => 'planned',
	),
	'pipeline.supplier_promotions' => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-distributors:xchange', 'mmi-distributors:skuport', 'mmi-distributors:plugivery' ),
		'title'     => 'Promotions vs. your price',
		'pitch'     => 'Compares each supplier promotion with your current price in the catalog browser.',
		'owns'      => '',
		'debt'      => 'Phase 3: Distributors fetches its own feeds (ADR-0016)',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'pipeline.promo_cost' => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-distributors:xchange', 'mmi-reverb-integration' ),
		'title'     => 'Promotional cost',
		'pitch'     => 'Imports keep each supplier promotion\'s cost, so order costs and margins use what the supplier charged while the promotion ran.',
		'kind'      => 'background',
		'status'    => 'live',
	),
	'pipeline.plugivery_stock' => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-distributors:plugivery' ),
		'title'     => 'Plugivery stock sync',
		'pitch'     => 'Keeps product stock in step with the Plugivery feed.',
		'kind'      => 'background',
		'status'    => 'planned',
	),
	'pipeline.supplier_presets' => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-data-pipeline' ),
		'title'     => 'SkuPort and Plugivery import presets',
		'pitch'     => 'Ready-made Field Mapping presets for SkuPort and Plugivery feeds.',
		'kind'      => 'ui',
		'status'    => 'planned',
	),
	'plugivery.fulfillment'    => array(
		'provider'  => 'mmi-distributors',
		'consumers' => array( 'mmi-reverb-integration' ),
		'title'     => 'Plugivery software delivery',
		'pitch'     => 'Buys licenses from Plugivery and delivers them, like XChange and SkuPort.',
		'kind'      => 'background',
		'status'    => 'planned',
	),
	'pipeline.seo_sources'     => array(
		'provider'  => 'mmi-data-pipeline',
		'consumers' => array( 'mmi-seo' ),
		'title'     => 'Why products aren\'t ready for SEO',
		'pitch'     => 'Shows why each product has no maker\'s description yet (no page found, page gone, site refused, not applied) and opens the place to fix it.',
		'owns'      => 'Product content found by Data Pipeline',
		'kind'      => 'ui',
		'status'    => 'live',
	),
	'seo.organization_policy'  => array(
		'provider'  => 'mmi-google-services',
		'consumers' => array( 'mmi-seo' ),
		'title'     => 'Return and shipping policy schema',
		'pitch'     => 'Publishes your return and shipping policy in Organization schema for Google.',
		'kind'      => 'background',
		'status'    => 'planned',
	),
);
