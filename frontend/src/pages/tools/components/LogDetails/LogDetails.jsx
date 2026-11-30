import { __, sprintf } from 'lib/i18n';

import { Badge, BadgeTones } from 'components/Badge';
import { Button } from 'components/Button';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { ActionDot } from '../ActionDot';
import { DetailCard, DetailField, DetailFieldPair } from '../DetailCard';
import { FirewallDecisionCard } from './FirewallDecisionCard';
import { useLogDetails } from '../../hooks/useLogDetails';
import s from './styles.module.css';

/**
 * The expanded row of Live Traffic: one request in full, with the actions that
 * act on its address.
 *
 * @param {Object}   props
 * @param {Object}   props.seed                   the list row
 * @param {Function} [props.onViewRecentRequests] `( ip ) => void`
 */
export const LogDetails = ( { seed, onViewRecentRequests } ) => {
	const {
		log,
		hasUser,
		resultLabel,
		resultTone,
		statusLabel,
		time,
		requestSize,
		responseSize,
		username,
		initial,
		canBlockIp,
		blocking,
		handleBlockIP,
		handleViewRecentRequests,
	} = useLogDetails( { seed, onViewRecentRequests } );

	return (
		<div
			className={ s.panel }
			onClick={ ( e ) => e.stopPropagation() }
			role="presentation"
		>
			<header className={ s.header }>
				<div className={ s.headerId }>
					<ActionDot action={ log.system_type } />
					<TruncatedLabel
						bare
						className={ s.headerTitle }
						text={ sprintf(
							/* translators: %d: the request log entry's number. */
							__( 'Request #%d' ),
							log.id
						) }
					/>
				</div>
				<div className={ s.headerMeta }>
					<Badge tone={ resultTone }>{ resultLabel }</Badge>
					<span className={ s.divider } aria-hidden="true" />
					<Badge tone={ BadgeTones.SILVER }>
						{ log.method || '–' }
					</Badge>
					<span className={ s.divider } aria-hidden="true" />
					<Badge tone={ BadgeTones.SILVER }>{ statusLabel }</Badge>
					<span className={ s.divider } aria-hidden="true" />
					<TruncatedLabel bare className={ s.time } text={ time } />
				</div>
			</header>

			<FirewallDecisionCard row={ log } wide />

			<div className={ s.columns }>
				<DetailCard title={ __( 'Request' ) }>
					<DetailField label={ __( 'URI' ) } value={ log.uri } />
					<DetailField label={ __( 'Path' ) } value={ log.path } />
					<DetailField
						label={ __( 'Query' ) }
						value={ log.query_string }
					/>
					<DetailFieldPair
						fields={ [
							[ __( 'Host' ), log.host ],
							[ __( 'Protocol' ), log.http_version ],
						] }
					/>
					<DetailField
						label={ __( 'Content type' ) }
						value={ log.mime_type }
					/>
				</DetailCard>

				<DetailCard title={ __( 'Client' ) }>
					<DetailFieldPair
						fields={ [
							[ __( 'IP address' ), log.ip ],
							[ __( 'Country' ), log.country ],
						] }
					/>
					<DetailField
						label={ __( 'X-Forwarded-For' ) }
						value={ log.x_forwarded_for }
					/>
					<DetailField
						label={ __( 'User agent' ) }
						value={ log.user_agent }
					/>
					<DetailField
						label={ __( 'Referer' ) }
						value={ log.referer }
					/>
				</DetailCard>

				<div className={ s.stack }>
					<DetailCard title={ __( 'Transfer' ) }>
						<DetailFieldPair
							fields={ [
								[ __( 'Request size' ), requestSize ],
								[ __( 'Response size' ), responseSize ],
							] }
						/>
					</DetailCard>
					{ hasUser && (
						<DetailCard title={ __( 'Signed-in user' ) }>
							<div className={ s.user }>
								<span className={ s.avatar } aria-hidden="true">
									{ initial }
								</span>
								<span className={ s.userText }>
									<span className={ s.userName }>
										{ username || __( '(unknown)' ) }
									</span>
									<span className={ s.userId }>
										{ sprintf(
											/* translators: %d: a WordPress user ID. */
											__( 'User ID #%d' ),
											log.user_id
										) }
									</span>
								</span>
							</div>
						</DetailCard>
					) }
				</div>
			</div>

			<div className={ s.actions }>
				{ /* Writing an access rule is a network action — a subsite
				     administrator gets no button, only the log itself. */ }
				{ canBlockIp && (
					<Button
						variant="dangerSubtle"
						disabled={ ! log.ip }
						loading={ blocking }
						onClick={ handleBlockIP }
					>
						{ __( 'Block IP' ) }
					</Button>
				) }
				<Button
					disabled={ ! log.ip }
					onClick={ handleViewRecentRequests }
				>
					{ __( 'View recent requests' ) }
				</Button>
			</div>
		</div>
	);
};
