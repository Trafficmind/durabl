/**
 * Sample tracked URLs for the locked Tracked URLs section, so the card behind the
 * upsell reads as daily tracking at work rather than "No URLs are tracked yet".
 *
 * Only ever rendered behind the section's upsell and its Premium badge; see
 * `lib/premiumPreview`. Fixed ISO timestamps rather than "now"-relative ones: the
 * builder feeds TanStack's `placeholderData`, which can re-run it on every render
 * while the query has no real data, so a value derived from the clock would never
 * settle.
 */

const ITEMS = [
	{
		url: 'https://www.example.com/',
		last_score: 96,
		last_status: 'success',
		last_run_at: '2026-07-27T06:12:00Z',
		next_run_at: '2026-07-28T06:41:00Z',
	},
	{
		url: 'https://www.example.com/pricing',
		last_score: 89,
		last_status: 'success',
		last_run_at: '2026-07-27T06:20:00Z',
		next_run_at: '2026-07-28T06:58:00Z',
	},
	{
		url: 'https://www.example.com/blog',
		last_score: 74,
		last_status: 'success',
		last_run_at: '2026-07-27T06:35:00Z',
		next_run_at: '2026-07-28T07:02:00Z',
	},
];

/**
 * The installation's tracked URLs in the `{ items, limit, used }` envelope the
 * real endpoint returns, the budget shown full as a fully used plan would be.
 */
export const buildPreviewTrackedUrls = () => ( {
	items: ITEMS.map( ( item, index ) => ( {
		id: index + 1,
		removable: true,
		...item,
	} ) ),
	limit: ITEMS.length,
	used: ITEMS.length,
} );
