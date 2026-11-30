import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { ChevronRightIcon } from 'assets/icons';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { SEVERITY_LABELS } from '../../sslHealth';
import { useSslIssuesCard } from './hooks/useSslIssuesCard';

import styles from './ssl-issues-card.module.css';

/**
 * The failed checks of the last SSL Labs assessment, most severe first, with a
 * fix where this plugin has one: raising the edge's minimum TLS version, and a
 * link to the DNS page for a CAA record. Every other issue is information only.
 * Before the first check the count is a dash and the list says it is unchecked.
 */
export const SslIssuesCard = () => {
	const {
		issues,
		isLoading,
		unavailable,
		checked,
		countLabel,
		emptyLabel,
		reportUrl,
		handleDisableLegacyTls,
	} = useSslIssuesCard();

	return (
		<PageCard
			title={ __( 'Issues found' ) }
			padding="none"
			divided={ false }
			className={ styles.card }
			headClassName={ styles.head }
			contentClassName={ styles.body }
			actions={
				<TruncatedLabel
					bare
					className={ styles.count }
					text={ countLabel }
				/>
			}
			unavailable={ unavailable }
			hasData={ checked }
		>
			{ 0 === issues.length ? (
				<div className={ styles.empty }>
					<NoData
						isLoading={ isLoading }
						unavailable={ unavailable }
						unavailableText={ __(
							'The SSL security test report is currently unavailable'
						) }
						label={ emptyLabel }
					/>
				</div>
			) : (
				<ul className={ styles.list }>
					{ issues.map( ( issue ) => (
						<li key={ issue.key } className={ styles.item }>
							<span
								className={ classNames(
									styles.severity,
									styles[ issue.severity ]
								) }
							>
								{ SEVERITY_LABELS[ issue.severity ] }
							</span>
							<span className={ styles.text }>
								<TruncatedLabel
									bare
									className={ styles.title }
									text={ issue.title }
								/>
								{ issue.note && (
									<span className={ styles.note }>
										{ issue.note }
									</span>
								) }
							</span>
							{ issue.showsDisable && (
								<button
									type="button"
									className={ styles.link }
									onClick={ handleDisableLegacyTls }
									disabled={ ! issue.canDisable }
								>
									{ __( 'Disable' ) }
								</button>
							) }
							{ '' !== issue.addRecordUrl && (
								<a
									className={ styles.link }
									href={ issue.addRecordUrl }
								>
									{ __( 'Add record' ) }
								</a>
							) }
							{ reportUrl ? (
								<a
									className={ styles.chevron }
									href={ reportUrl }
									target="_blank"
									rel="noopener noreferrer"
									aria-label={ __( 'View Qualys report' ) }
								>
									<ChevronRightIcon
										size={ 20 }
										strokeWidth={ 1.6 }
									/>
								</a>
							) : (
								<span
									className={ styles.chevron }
									aria-hidden="true"
								>
									<ChevronRightIcon
										size={ 20 }
										strokeWidth={ 1.6 }
									/>
								</span>
							) }
						</li>
					) ) }
				</ul>
			) }
		</PageCard>
	);
};
