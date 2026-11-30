import { Button } from 'components/Button';
import { __ } from 'lib/i18n';
import DeliveryMetrics from './DeliveryMetrics';
import { ExternalLinkIcon } from 'assets/icons';
import { NoData } from 'components/NoData';
import BackButton from './BackButton';
import PerformanceSummary from './PerformanceSummary';
import Recommendations from './Recommendations';
import ErrorBanner from 'components/ErrorBanner';
import { useBenchmarkingDetails } from '../hooks/useBenchmarkingDetails';
import { PageContainer } from 'components/PageContainer';

import styles from '../performance.module.css';

function BenchmarkingDetails( { id, onBack } ) {
	const {
		data,
		isLoading,
		error,
		retry,
		score,
		downloadJson,
		downloadHtml,
		downloading,
		pageUrl,
		pagePath,
	} = useBenchmarkingDetails( id );

	if ( error ) {
		return (
			<div className={ styles.detailsPage }>
				<div className={ styles.detailsHeader }>
					<BackButton onBack={ onBack } />
				</div>
				<ErrorBanner message={ error } onRetry={ retry } />
			</div>
		);
	}

	if ( ! data?.audits || isLoading ) {
		return (
			<div className={ styles.detailsPage }>
				<div className={ styles.detailsHeader }>
					<BackButton onBack={ onBack } />
				</div>
				<NoData />
			</div>
		);
	}

	return (
		<PageContainer direction="column">
			<BackButton onBack={ onBack } />
			<div className={ styles.overview }>
				<div className={ styles.titleRow }>
					{ pageUrl && (
						<a
							href={ pageUrl }
							title={ pageUrl }
							aria-label={ pageUrl }
							target="_blank"
							rel="noopener noreferrer"
							className={ styles.urlTitle }
						>
							{ pagePath }
							<ExternalLinkIcon
								size={ 20 }
								strokeWidth={ 1.3 }
								className={ styles.urlTitleIcon }
							/>
						</a>
					) }
					<div className={ styles.downloads }>
						<Button
							variant="secondary"
							className={ styles.downloadButton }
							onClick={ downloadJson }
						>
							{ __( 'Download JSON' ) }
						</Button>
						<Button
							variant="secondary"
							className={ styles.downloadButton }
							onClick={ downloadHtml }
							disabled={ downloading }
						>
							{ __( 'Download HTML report' ) }
						</Button>
					</div>
				</div>
				<PerformanceSummary score={ score } audits={ data.audits } />
			</div>
			<DeliveryMetrics id={ id } />

			<Recommendations audits={ data.audits } />
		</PageContainer>
	);
}

export default BenchmarkingDetails;
