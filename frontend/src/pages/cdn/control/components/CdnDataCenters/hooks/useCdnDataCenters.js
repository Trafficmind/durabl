import { __ } from 'lib/i18n';
import { formatDateTimeStamp } from 'lib/dates';
import { countryCodeFromDatacenterCode } from 'lib/datacenters';
import { useCdnStorageQuery } from '../../../hooks/useCdnControlApi';
import { DATA_CENTER_LABELS } from '../../../constants';

const formatRefreshedAt = ( value ) =>
	value ? formatDateTimeStamp( value ) : __( 'Never' );

export const useCdnDataCenters = () => {
	const storageQuery = useCdnStorageQuery();

	const rows = ( storageQuery.data?.data?.synced_dc ?? [] ).map(
		( dc, index ) => ( {
			key: dc.name || String( index ),
			label: dc.label || DATA_CENTER_LABELS[ dc.name ] || __( 'Unknown' ),
			country: countryCodeFromDatacenterCode( dc.name ),
			refreshTime: formatRefreshedAt( dc.refreshed_at ),
			status: dc.status,
		} )
	);

	return {
		loading: storageQuery.isLoading,
		isError: storageQuery.isError,
		rows,
	};
};
