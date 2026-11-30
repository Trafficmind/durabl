<?php

namespace Durabl\Plugin\Tools\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Core Web Vitals categorisation thresholds (Web Vitals specification).
 *
 * LCP and INP are in milliseconds. CLS is a dimensionless score.
 */
class WebVitalsThresholds {

	// ── LCP (Largest Contentful Paint, ms) ───────────────────────────────────────
	const LCP_GOOD = 2500;
	const LCP_POOR = 4000;

	// ── INP (Interaction to Next Paint, ms) ───────────────────────────────────────
	const INP_GOOD = 100;
	const INP_POOR = 300;

	// ── CLS (Cumulative Layout Shift, dimensionless) ──────────────────────────────
	const CLS_GOOD = 0.2;
	const CLS_POOR = 0.5;

	// ── Category labels ───────────────────────────────────────────────────────────
	const CAT_GOOD              = 'good';
	const CAT_NEEDS_IMPROVEMENT = 'needsImprovement';
	const CAT_POOR              = 'poor';

	/**
	 * Thresholds keyed by metric column name.
	 *
	 * @var array<string,array{good:float|int,poor:float|int}>
	 */
	const METRIC_THRESHOLDS = array(
		'lcp' => array(
			'good' => self::LCP_GOOD,
			'poor' => self::LCP_POOR,
		),
		'inp' => array(
			'good' => self::INP_GOOD,
			'poor' => self::INP_POOR,
		),
		'cls' => array(
			'good' => self::CLS_GOOD,
			'poor' => self::CLS_POOR,
		),
	);
}
