import { Fragment } from '@wordpress/element';
import { __, sprintf } from 'lib/i18n';

import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { NoData } from 'components/NoData';
import { Note } from 'components/Note';
import { PageCard } from 'components/PageCard';
import { ProgressBar } from 'components/ProgressBar';
import { CheckAgainIcon } from 'assets/icons';
import { HealthView, useSslHealthCard } from './hooks/useSslHealthCard';

import styles from './ssl-health-card.module.css';

const URL_PATTERN = /(https?:\/\/[^\s]+)/;

const linkified = ( message ) =>
	message.split( URL_PATTERN ).map( ( part, index ) =>
		index % 2 ? (
			<a
				key={ index }
				href={ part }
				target="_blank"
				rel="noopener noreferrer"
			>
				{ part }
			</a>
		) : (
			part
		)
	);

// SSL Labs' own `info` messages, shown as sent, before any check is requested.
const InfoMessages = ( { messages } ) =>
	messages.length > 0 && (
		<ul className={ styles.messages }>
			{ messages.map( ( message ) => (
				<li key={ message }>{ linkified( message ) }</li>
			) ) }
		</ul>
	);

const RING_SIZE = 112;
const RING_STROKE = 10;
const RING_RADIUS = ( RING_SIZE - RING_STROKE ) / 2;
const RING_LENGTH = 2 * Math.PI * RING_RADIUS;

const ScoreRing = ( { score } ) => (
	<div className={ styles.ring }>
		<svg
			width={ RING_SIZE }
			height={ RING_SIZE }
			viewBox={ `0 0 ${ RING_SIZE } ${ RING_SIZE }` }
			aria-hidden="true"
		>
			<circle
				className={ styles.ringTrack }
				cx={ RING_SIZE / 2 }
				cy={ RING_SIZE / 2 }
				r={ RING_RADIUS }
				strokeWidth={ RING_STROKE }
				fill="none"
			/>
			<circle
				className={ styles.ringArc }
				cx={ RING_SIZE / 2 }
				cy={ RING_SIZE / 2 }
				r={ RING_RADIUS }
				strokeWidth={ RING_STROKE }
				fill="none"
				strokeLinecap="round"
				strokeDasharray={ RING_LENGTH }
				strokeDashoffset={ RING_LENGTH * ( 1 - ( score ?? 0 ) / 100 ) }
				transform={ `rotate(-90 ${ RING_SIZE / 2 } ${
					RING_SIZE / 2
				})` }
			/>
		</svg>
		<span className={ styles.ringValue }>{ score ?? '—' }</span>
	</div>
);

// The score ring and its rows; before the first check every value is a dash.
const Summary = ( { score, rows } ) => (
	<div className={ styles.summary }>
		<ScoreRing score={ score } />
		<dl className={ styles.scores }>
			{ rows.map( ( row ) => (
				<div key={ row.key } className={ styles.scoreRow }>
					<dt>{ row.label }</dt>
					<dd>{ row.value ?? '—' }</dd>
				</div>
			) ) }
		</dl>
	</div>
);

/**
 * SSL Health: the score SSL Labs' rating guide gives this site's TLS setup, the
 * protocols it offers and when it was last checked. The assessment runs on
 * Qualys's servers, so before a check is started the card shows its empty score
 * with SSL Labs' terms and messages under it.
 */
export const SslHealthCard = () => {
	const {
		view,
		host,
		messages,
		termsUrl,
		reportUrl,
		progress,
		lastCheckFailed,
		score,
		scoreRows,
		protocols,
		checkedLabel,
		canCheck,
		checking,
		handleCheck,
	} = useSslHealthCard();

	return (
		<PageCard
			title={ __( 'SSL health' ) }
			padding="none"
			className={ styles.card }
			headClassName={ styles.head }
			contentClassName={ styles.body }
			hasData={ HealthView.REPORT === view }
			unavailable={ HealthView.UNREADABLE === view }
			actions={
				canCheck && (
					<button
						type="button"
						className={ styles.checkAgain }
						disabled={ checking }
						onClick={ handleCheck }
					>
						<CheckAgainIcon size={ 20 } />
						{ __( 'Check again' ) }
					</button>
				)
			}
		>
			{ ( HealthView.LOADING === view ||
				HealthView.UNREADABLE === view ) && (
				<NoData
					isLoading={ HealthView.LOADING === view }
					unavailable={ HealthView.UNREADABLE === view }
					unavailableText={ __(
						'The SSL security test report is currently unavailable'
					) }
				/>
			) }

			{ HealthView.PRIVATE_HOST === view && (
				<div className={ styles.centered }>
					<Note tone="caution" fill>
						{ sprintf(
							/* translators: %s: the site's hostname */
							__(
								'SSL Labs can only check a site that is reachable from the internet, and %s is not'
							),
							host
						) }
					</Note>
				</div>
			) }

			{ HealthView.NEVER_CHECKED === view && (
				<>
					{ lastCheckFailed && (
						<Note tone="caution" fill>
							{ __(
								'The last check could not be completed. Try again in a few minutes.'
							) }
						</Note>
					) }
					<Summary score={ score } rows={ scoreRows } />
					<div className={ styles.empty }>
						<p className={ styles.disclosure }>
							{ sprintf(
								/* translators: %s: the site's hostname */
								__(
									'The check is run by Qualys SSL Labs: %s is sent to them, and their servers connect to it over HTTPS. The result is not published.'
								),
								host
							) }{ ' ' }
							<a
								href={ termsUrl }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ __( 'SSL Labs Terms of Use' ) }
							</a>
						</p>
						<InfoMessages messages={ messages } />
						<Button loading={ checking } onClick={ handleCheck }>
							{ __( 'Check SSL health' ) }
						</Button>
					</div>
				</>
			) }

			{ HealthView.RUNNING === view && (
				<div className={ styles.empty }>
					<p className={ styles.lead }>
						{ sprintf(
							/* translators: %s: the site's hostname */
							__(
								'SSL Labs is checking %s. This takes a minute or two; you can leave this page.'
							),
							host
						) }
					</p>
					<ProgressBar percent={ Math.max( 5, progress ) } />
				</div>
			) }

			{ HealthView.REPORT === view && (
				<>
					{ lastCheckFailed && (
						<Note tone="caution" fill>
							{ __(
								'The last check could not be completed. The result below is from the previous one.'
							) }
						</Note>
					) }
					<Summary score={ score } rows={ scoreRows } />
					<div className={ styles.protocols }>
						<span className={ styles.protocolsLabel }>
							{ __( 'Protocols' ) }
						</span>
						<span className={ styles.chips }>
							{ protocols.map( ( protocol ) => (
								<Badge
									key={ protocol.name }
									tone={
										protocol.legacy
											? BadgeTones.CAUTION_SURFACE
											: BadgeTones.SUCCESS_SURFACE
									}
									className={ styles.chip }
								>
									{ protocol.name }
								</Badge>
							) ) }
						</span>
					</div>
					<p className={ styles.footer }>
						{ reportUrl ? (
							<a
								className={ styles.reportLink }
								href={ reportUrl }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ checkedLabel }
							</a>
						) : (
							checkedLabel
						) }
						{ messages.map( ( message ) => (
							<Fragment key={ message }>
								{ ' · ' }
								{ linkified( message ) }
							</Fragment>
						) ) }
					</p>
				</>
			) }
		</PageCard>
	);
};
