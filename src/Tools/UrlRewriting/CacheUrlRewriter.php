<?php
namespace Durabl\Plugin\Tools\UrlRewriting;

use Durabl\Plugin\Access\AccessGate;
use Durabl\Plugin\Access\FeaturesState;
use Durabl\Plugin\Access\NetworkOptions;
use Durabl\Plugin\Service\DomainSettingsService;

defined( 'ABSPATH' ) || exit;

/**
 * Caching's public-side static-asset URL rewriter. Active when the account still
 * carries the Caching entitlement, the caching dashboard toggle is on
 * (`OPTION_CACHE_ENABLED`) and a CDN host is configured (`OPTION_CACHE_DOMAIN`,
 * seeded from the upstream `system_domain` on domain registration — a bare host,
 * no path). All the URL-matching mechanics live in {@see AbstractUrlRewriter};
 * this class only supplies the cache-specific gate and target host.
 *
 * **The entitlement is part of the gate, not just the local toggle.** The toggle
 * is the operator's intent; the feature key is whether the account may still act
 * on it. On a downgrade {@see \Durabl\Plugin\Service\FeatureTransitionService}
 * switches the toggle off and persists that, but this check is what makes the
 * public site stop serving from an edge the account no longer pays for on the
 * *very next request* — before any of that has run, and even if it never does
 * (option write failed, features cleared by a path that predates the handler).
 * Same key the REST surface gates on, so the rewriter is live exactly when the
 * API that controls it is open.
 *
 * **Not active on REST, AJAX, JSON or feed responses**, by way of
 * {@see AbstractUrlRewriter::rewrites_stored_values()} — that gate is shared and
 * this class is meant to inherit it. The cache host is a foreign host, so a URL
 * carrying it that gets saved into `post_content` (the media modal and
 * `/wp/v2/media` both hand one to the editor) is a dead link the day the
 * entitlement lapses. The cost is that an image inside an AJAX-delivered HTML
 * fragment comes from the origin rather than the edge; pages keep full edge
 * delivery, because their content is rewritten at render time.
 */
class CacheUrlRewriter extends AbstractUrlRewriter {

	protected function is_rewrite_enabled(): bool {
		return AccessGate::feature( FeaturesState::CACHING )
			&& (bool) NetworkOptions::get( DomainSettingsService::OPTION_CACHE_ENABLED );
	}

	protected function rewrite_target(): string {
		return (string) NetworkOptions::get( DomainSettingsService::OPTION_CACHE_DOMAIN, '' );
	}
}
