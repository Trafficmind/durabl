import { canManageNetwork } from 'lib/networkScope';
import { PER_PAGE_OPTIONS } from 'components/TablePagination';
import { useGate } from 'hooks/useFeatureGate';
import { PAGE_GATES } from 'lib/pageGates';
import { isCredentialUnavailable } from '../credential';
import { usePerformancePathPicker } from './usePerformancePathPicker';
import {
	useTrackedUrlsQuery,
	useAddTrackedUrlMutation,
	useDeleteTrackedUrlMutation,
} from './usePerformanceApi';
import { makeTrackedColumns } from '../components/trackedColumns';
import { buildPreviewTrackedUrls } from './previewTrackedUrls';
import { usePagedRows } from '../../tools/hooks/usePagedRows';
export const useTrackedUrls = () => {
	// Tracked URLs are the page's one paid section: without their capability the
	// section shows sample rows behind its upsell instead of an empty card, and
	// the query is not sent (`useTrackedUrlsQuery` reads the same gate).
	const gate = useGate( PAGE_GATES.performanceTracked.requires, {
		passive: true,
	} );
	const preview = ! gate.loading && ! gate.unlocked;
	const query = useTrackedUrlsQuery(
		preview ? buildPreviewTrackedUrls : undefined
	);
	const add = useAddTrackedUrlMutation();
	const remove = useDeleteTrackedUrlMutation();
	const canManage = canManageNetwork();
	const picker = usePerformancePathPicker( canManage );
	const busy = add.isPending || remove.isPending;
	const full = ! query.data || query.data.used >= query.data.limit;
	const { pageRows, pagination } = usePagedRows( query.data?.items ?? [], {
		perPageOptions: PER_PAGE_OPTIONS,
	} );
	const removeUrl = ( id ) => {
		if ( canManage && ! preview && ! busy ) {
			remove.mutate( id );
		}
	};
	return {
		...picker,
		// The section's lock: the upsell overlay, its CTA and the sample badge.
		locked: preview,
		reason: gate.reason,
		capability: gate.capability,
		canManage,
		busy,
		full,
		data: query.data,
		rows: pageRows,
		pagination,
		loading: query.isLoading,
		error: query.isError,
		// No credential yet is a setup stage, not a broken read: the add form,
		// the counter and the column headers stay under the page's banner.
		keepControls: query.isError && isCredentialUnavailable( query.error ),
		columns: makeTrackedColumns( { canManage, busy, remove: removeUrl } ),
		add: ( event ) => {
			event.preventDefault();
			if ( ! canManage || preview || full || busy ) {
				return;
			}
			add.mutate( picker.path ? { path: picker.path } : {}, {
				onSuccess: picker.resetPath,
			} );
		},
		remove: removeUrl,
	};
};
