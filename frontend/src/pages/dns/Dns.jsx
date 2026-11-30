import { __, sprintf } from 'lib/i18n';

import { DisabledFieldset } from 'components/DisabledFieldset';
import { PremiumUpsellModal } from 'components/PremiumUpsellModal';
import DnsRecordList from './records/components/DnsRecordList';
import DnsQueries, { DnsQueriesDownloadButton } from './queries';
import { useCurrentDomain } from 'hooks/useCurrentDomain';
import { PageHeader } from 'components/PageHeader';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { useDnsPage } from './hooks/useDnsPage';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';

import styles from './dns.module.css';

const TABS = [
	{ key: 'records', label: __( 'Records' ) },
	{ key: 'queries', label: __( 'Queries' ) },
];

const TAB_KEYS = TABS.map( ( tab ) => tab.key );

export const Dns = () => {
	const {
		activeTab,
		setActiveTab,
		period,
		setPeriod,
		items,
		handleItemsChange,
		unlocked,
		reason,
		capability,
		loading,
		recordsReadOnly,
		locked,
	} = useDnsPage( TAB_KEYS );
	// Don't fire the shared domain-settings request behind a gate we can't use —
	// a lapsed zone's names come from local caches, so that read stays cheap.
	const { domain } = useCurrentDomain( {
		enabled: unlocked || recordsReadOnly,
	} );

	const renderTab = ( key ) => {
		switch ( key ) {
			case 'records':
				return (
					<DnsRecordList
						domainName={ domain }
						readOnly={ recordsReadOnly }
					/>
				);
			case 'queries':
				return (
					<DnsQueries
						period={ period }
						items={ items }
						onItemsChange={ handleItemsChange }
					/>
				);
			default:
				return null;
		}
	};

	const handleTabSelect = ( key ) => {
		setActiveTab( key );
	};

	if ( loading ) {
		return null;
	}

	const headerByTab = {
		records: {
			title: __( 'DNS Records' ),
			subtitle: __( 'Manage DNS records served by Trafficmind' ),
		},
		queries: {
			title: __( 'DNS Queries' ),
			subtitle: sprintf(
				// translators: %s: domain name
				__( 'DNS queries answered by Trafficmind for %s' ),
				domain
			),
		},
	};

	const header = headerByTab[ activeTab ];
	const isQueries = activeTab === 'queries';

	return (
		<PageContainer direction="column">
			<PageHeader
				title={ header.title }
				subtitle={ header.subtitle }
				period={ period }
				onPeriodChange={ setPeriod }
				// Records is a management table with no time dimension — the
				// selector belongs to Queries only.
				showPeriod={ isQueries }
				// Behind the gate the tab renders a premium-preview sample, so
				// changing the range refetches nothing — leaving it live only
				// suggests the sample is this site's own data.
				periodDisabled={ ! unlocked }
				printClass={ isQueries ? 'printable-content' : undefined }
				printDisabled={ ! unlocked }
				actions={
					isQueries ? (
						<DnsQueriesDownloadButton
							period={ period }
							items={ items }
							disabled={ ! unlocked }
						/>
					) : null
				}
			>
				<SegmentedTabs
					tabs={ TABS }
					activeKey={ activeTab }
					onSelect={ handleTabSelect }
					label={ __( 'DNS tabs' ) }
				/>
			</PageHeader>
			<PageErrorBanner feature={ __( 'DNS' ) } />
			<div
				className={ `${ styles.gateWrap }${
					reason && locked ? ` ${ styles.gateWrapGated }` : ''
				}` }
			>
				<DisabledFieldset disabled={ locked }>
					{ renderTab( activeTab ) }
				</DisabledFieldset>
				{ reason && locked && (
					<PremiumUpsellModal
						reason={ reason }
						capability={ capability }
						title={ __( 'Unlock DNS analytics' ) }
						subtitle={ __(
							'Explore DNS query activity and response patterns'
						) }
						features={ [
							__( 'Real-time DNS statistics' ),
							__( 'DNS query analytics' ),
							__( 'Traffic maps and insights' ),
							__( 'DNS query breakdowns' ),
							__( 'Export detailed reports' ),
						] }
					/>
				) }
			</div>
		</PageContainer>
	);
};
