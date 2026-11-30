/**
 * Sample cache rules for a locked Caching → Rules tab, so the list reads as a
 * configured rule set rather than "No rules found".
 *
 * Only ever rendered behind the upsell overlay; see `lib/premiumPreview`.
 */

// `expression` is parsed by `caching/rules/utils.js#parseExpression` to build
// each card's human label, so these use the real edge expression syntax over
// the `RULE_TYPES` field tokens. An empty expression means "All incoming
// requests". `action_parameters.cache` drives the eligible/bypass filter.
const RULES = [
	{
		name: 'Cache static assets',
		expression:
			'(file_extension in ["css","js","woff2","png","jpg","svg"])',
		cache: true,
	},
	{
		name: 'Bypass cart and checkout',
		expression: '(uri_path contains "/checkout")',
		cache: false,
	},
	{
		name: 'Cache blog posts',
		expression: '(uri_path contains "/blog")',
		cache: true,
	},
	{
		name: 'Bypass signed-in sessions',
		expression: '(cookie contains "wordpress_logged_in")',
		cache: false,
	},
	{
		name: 'Cache all other eligible requests',
		expression: '',
		cache: true,
	},
	{
		name: 'Bypass WordPress admin previews',
		expression: '(uri_query_string contains "preview=true")',
		cache: false,
	},
];

/**
 * `getCacheRulesList` envelope. The endpoint returns the paginated REST body
 * directly (`{ data, totalCount }`), though the list pages client-side and only
 * reads `data`.
 */
export const buildPreviewCacheRules = () => ( {
	data: RULES.map( ( rule, index ) => ( {
		id: `preview-rule-${ index + 1 }`,
		name: rule.name,
		expression: rule.expression,
		// One disabled rule so the toggle column shows both states.
		enabled: index !== 3,
		action_parameters: { cache: rule.cache },
	} ) ),
	totalCount: RULES.length,
} );
