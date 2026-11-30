import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { Badge, BadgeTones } from 'components/Badge';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useCurrentCertificateCard } from './hooks/useCurrentCertificateCard';

import styles from './current-certificate-card.module.css';

const STATUS_TONE = {
	valid: BadgeTones.SUCCESS_SURFACE,
	invalid: BadgeTones.CRITICAL_SURFACE,
};

/**
 * The certificate this site serves, as the last SSL Labs report saw it: who issued
 * it, the names it covers, how much of its validity is left, its validation level,
 * key and signature. Before the first report every field is a dash and the
 * validity bar is empty.
 */
export const CurrentCertificateCard = () => {
	const {
		cert,
		isLoading,
		unavailable,
		showsNoData,
		statusKey,
		statusLabel,
		issuer,
		hosts,
		expired,
		expiringSoon,
		remainingLabel,
		validityLabel,
		remainingPercent,
		details,
	} = useCurrentCertificateCard();

	return (
		<PageCard
			title={ __( 'Current certificate' ) }
			padding="none"
			className={ styles.card }
			headClassName={ styles.head }
			contentClassName={ styles.body }
			unavailable={ unavailable }
			actions={
				cert && (
					<Badge
						tone={ STATUS_TONE[ statusKey ] }
						className={ styles.pill }
					>
						{ statusLabel }
					</Badge>
				)
			}
		>
			{ showsNoData && (
				<NoData
					isLoading={ isLoading }
					unavailable={ unavailable }
					unavailableText={ __(
						'The SSL security test report is currently unavailable'
					) }
				/>
			) }

			{ ! showsNoData && (
				<>
					<div className={ styles.identity }>
						<span className={ styles.issuer }>{ issuer }</span>
						{ hosts && (
							<TruncatedLabel
								bare
								className={ styles.hosts }
								text={ hosts }
							/>
						) }
					</div>
					<div className={ styles.validity }>
						<div className={ styles.validityHead }>
							<span
								className={ classNames(
									styles.remaining,
									( expired || expiringSoon ) &&
										styles.remainingWarn
								) }
							>
								{ expired ? __( 'Expired' ) : remainingLabel }
							</span>
							<span className={ styles.dates }>
								{ validityLabel }
							</span>
						</div>
						<span className={ styles.bar }>
							{ null !== remainingPercent && (
								<span
									className={ classNames(
										styles.barFill,
										( expired || expiringSoon ) &&
											styles.barFillWarn
									) }
									style={ {
										width: `${ remainingPercent }%`,
									} }
								/>
							) }
						</span>
					</div>

					<dl className={ styles.details }>
						<div className={ styles.field }>
							<dt>{ __( 'Validation' ) }</dt>
							<dd>{ details.validation }</dd>
						</div>
						<div className={ styles.field }>
							<dt>{ __( 'Key' ) }</dt>
							<dd>{ details.key }</dd>
						</div>
						<div className={ styles.field }>
							<dt>{ __( 'Signature' ) }</dt>
							<dd>{ details.signature }</dd>
						</div>
					</dl>
				</>
			) }
		</PageCard>
	);
};
