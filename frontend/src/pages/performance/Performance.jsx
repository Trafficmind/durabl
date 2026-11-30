import { __ } from 'lib/i18n';

import { useState } from '@wordpress/element';
import { useGatedPageLicenseSync } from 'lib/licenseSync';
import BenchmarkingTable from './components/BenchmarkingTable';
import BenchmarkingDetails from './components/BenchmarkingDetails';
import ErrorBanner from 'components/ErrorBanner';
import { useHistoryView } from './hooks/useHistoryView';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import { PageHeader } from 'components/PageHeader';
import { useCredentialNotice } from './hooks/useCredentialNotice';

export const Performance = () => {
	const [ selectedId, setSelectedId ] = useState( null );
	// Above the switch to a run's details, so Back returns to the open group.
	const historyView = useHistoryView();
	// The benchmark is free; only the tracked URLs are paid. The screen still
	// re-reads the license, so a just-bought (or cancelled) add-on shows on that
	// section without the page-load sync's 60s window.
	useGatedPageLicenseSync();
	const credentialNotice = useCredentialNotice();

	return (
		<PageContainer direction="column">
			{ /* The details view replaces the header with its own back bar, and
			     reports its own failed read inline (with a Retry) — so the page
			     banner would only repeat that one sentence. Both belong to the
			     list view. */ }
			{ ! selectedId && (
				<>
					<PageHeader
						title={ __( 'Performance Benchmarks' ) }
						subtitle={ __(
							'Test website performance and compare results over time'
						) }
						showPeriod={ false }
					/>
					<PageErrorBanner feature={ __( 'Performance' ) } />
					{ /* No credential yet is a setup stage the reads keep as
					     data, so the error banner above does not print it. */ }
					<ErrorBanner message={ credentialNotice } flush />
				</>
			) }

			<PageContainer direction="column">
				{ /* No reach gate here: a benchmark is enqueued for this blog's
				     own `home_url()` and the history is narrowed to it, so the
				     whole page is a subsite administrator's to use. */ }
				{ selectedId ? (
					<BenchmarkingDetails
						id={ selectedId }
						onBack={ () => setSelectedId( null ) }
					/>
				) : (
					<BenchmarkingTable
						onSelect={ setSelectedId }
						view={ historyView }
					/>
				) }
			</PageContainer>
		</PageContainer>
	);
};
