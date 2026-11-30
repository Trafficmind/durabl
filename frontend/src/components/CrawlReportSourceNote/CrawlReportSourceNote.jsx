import { useEffect, useRef } from '@wordpress/element';
import { useQueryClient } from '@tanstack/react-query';
import { __, sprintf } from 'lib/i18n';
import { Select } from 'components/Select';
import { useCrawlReportSource } from 'hooks/useCrawlReportSource';
import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { queryKeys } from 'lib/queryKeys';
import { joinSentences } from 'lib/sentences';

import styles from './styles.module.css';

const CONFIG_KEYS = [
	queryKeys.crawlDomain()[ 0 ],
	queryKeys.robotsStatus()[ 0 ],
	queryKeys.aiCrawlSettings()[ 0 ],
];

/**
 * Current routing coverage is distinct from retained local measurement history.
 *
 * @param {Object}  props             Component properties.
 * @param {boolean} props.showControl Whether to show the measurement note and selector.
 */
export const CrawlReportSourceNote = ( props ) => {
	const { showControl = true } = props;
	const report = useCrawlReportSource();
	const installation = useInstallationStatusQuery();
	const qc = useQueryClient();
	const previous = useRef( report.fingerprint );
	useEffect( () => {
		qc.invalidateQueries( { queryKey: queryKeys.crawlReportSource() } );
	}, [ installation.dataUpdatedAt, qc ] );
	useEffect( () => {
		const changed =
			!! previous.current && previous.current !== report.fingerprint;
		previous.current = report.fingerprint;
		if ( ! changed || ! report.fingerprint ) {
			return;
		}
		const obsolete = ( query ) =>
			query.meta?.crawlReport &&
			query.meta.fingerprint !== report.fingerprint;
		qc.cancelQueries( { predicate: obsolete } );
		qc.invalidateQueries( { predicate: obsolete, refetchType: 'none' } );
		const config = ( query ) => CONFIG_KEYS.includes( query.queryKey[ 0 ] );
		qc.cancelQueries( { predicate: config } ).then( () =>
			qc.invalidateQueries( { predicate: config } )
		);
	}, [ report.fingerprint, qc ] );

	if ( ! showControl ) {
		return null;
	}
	if ( report.isError ) {
		return (
			<span role="status">
				{ __( 'Crawl Control report coverage is unavailable' ) }
			</span>
		);
	}
	if ( ! report.data ) {
		return (
			<span role="status">
				{ __( 'Checking Crawl Control report coverage…' ) }
			</span>
		);
	}
	const { coverage, available_sources: sources } = report.data;
	const labels = {
		local: __( 'Local measurements' ),
		edge: __( 'Edge measurements' ),
	};
	const notes = {
		localNetwork: __(
			'Retained local measurements across this network — edge traffic is not included'
		),
	};
	const text =
		report.source === 'local' && report.data.collection?.enabled === false
			? __(
					'Local Crawl Control collection is disabled. Retained measurements remain available.'
			  )
			: report.source === 'local' &&
			  coverage.network &&
			  notes.localNetwork;
	// A site reading its own local measurements gets no note at all.
	if ( ! text && coverage.complete && sources.length < 2 ) {
		return null;
	}
	// Both translated before one is picked: the minifier folds a choice between
	// two `__()` calls into one call the extractor cannot read.
	const coverageIncomplete = __( 'Current proxy coverage is incomplete' );
	/* translators: 1: proxied sites, 2: total sites. */
	const coverageCounted = __( 'Current proxy coverage: %1$d of %2$d sites' );
	let coverageNote = '';
	if ( ! coverage.complete ) {
		coverageNote = coverageIncomplete;
	} else if (
		coverage.network &&
		typeof coverage.edge === 'number' &&
		typeof coverage.total === 'number'
	) {
		coverageNote = sprintf(
			coverageCounted,
			coverage.edge,
			coverage.total
		);
	}
	return (
		<span className={ styles.note }>
			{ sources.length > 1 && (
				<Select
					value={ report.source }
					onChange={ report.setSource }
					options={ sources.map( ( value ) => ( {
						value,
						label: labels[ value ],
					} ) ) }
					ariaLabel={ __( 'Crawl Control report source' ) }
					fit
				/>
			) }
			<span role="status">{ joinSentences( text, coverageNote ) }</span>
		</span>
	);
};
