import { __ } from 'lib/i18n';
import { PageCard } from 'components/PageCard';
import { NoData } from 'components/NoData';
import { ProgressBar } from 'components/ProgressBar';
import { CardFooterLink } from '../CardFooterLink';
import { useTopAttacks } from './hooks/useTopAttacks';
import styles from './styles.module.css';

const EMPTY_VALUE = '—';

// Loading and empty are two texts, picked by key — never a ternary between two
// `__()` calls (frontend CLAUDE.md → i18n).
const EMPTY_LABEL = {
	loading: __( 'Loading…' ),
	empty: __( 'No attacks in the last 24 hours' ),
};

/**
 * Top Attacks Blocked (Dashboard design): the OWASP rule groups that fired most
 * over the last 24 hours, with their sum under them.
 */
export const TopAttacks = () => {
	const { totalText, hasData, max, rows, isLoading, unavailable, rulesUrl } =
		useTopAttacks();

	return (
		<PageCard
			// The Dashboard's row wrapper sizes the card, as for Crawl Control.
			basis="auto"
			className={ styles.card }
			contentClassName={ styles.content }
			title={ __( 'Top attacks blocked' ) }
			subtitle={ __(
				'Blocked requests by OWASP rule group over the last 24 hours'
			) }
			unavailable={ unavailable }
			hasData={ hasData }
		>
			{ rows.length === 0 ? (
				<div className={ styles.empty }>
					<NoData
						isLoading={ isLoading }
						unavailable={ unavailable }
						label={ EMPTY_LABEL[ isLoading ? 'loading' : 'empty' ] }
					/>
				</div>
			) : (
				<div
					className={ styles.groups }
					role="table"
					aria-label={ __( 'Top attacks blocked' ) }
				>
					<div className={ styles.head } role="row">
						<span role="columnheader">{ __( 'Attack type' ) }</span>
						<span role="columnheader">{ __( 'Share' ) }</span>
						<span
							role="columnheader"
							className={ styles.headCount }
						>
							{ __( 'Blocked' ) }
						</span>
					</div>
					{ rows.map( ( row ) => (
						<div
							key={ row.key }
							className={ styles.group }
							role="row"
						>
							<span
								role="rowheader"
								className={ styles.groupName }
							>
								{ row.label }
							</span>
							<span role="cell" className={ styles.groupBar }>
								<ProgressBar
									value={ row.value }
									max={ max }
									className={ styles.track }
								/>
							</span>
							<span role="cell" className={ styles.groupCount }>
								{ row.valueText }
							</span>
						</div>
					) ) }
					<div className={ styles.totalRow } role="row">
						{ /* Across the name and share columns, so the label does not
						     widen the first one. */ }
						<span
							role="rowheader"
							aria-colspan={ 2 }
							className={ styles.totalLabel }
						>
							{ __( 'All blocked' ) }
						</span>
						<span role="cell" className={ styles.totalCount }>
							{ totalText ?? EMPTY_VALUE }
						</span>
					</div>
				</div>
			) }
			{ /* Not after a failed read with nothing to show: the WAF page reads the
			     same rules, so the link would lead to a second empty screen. */ }
			{ rulesUrl && ( hasData || ! unavailable ) && (
				<CardFooterLink href={ rulesUrl }>
					{ __( 'Manage WAF rules' ) }
				</CardFooterLink>
			) }
		</PageCard>
	);
};
