import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';
import { Flag } from 'components/Flag';
import { CopyButton } from 'components/CopyButton';
import { OwaspMatches } from 'components/OwaspMatches';
import {
	ShieldCheckIcon,
	ShieldAlertIcon,
	ShieldQuestionIcon,
} from 'assets/icons';
import { useLogSnapshotDetail } from './hooks/useLogSnapshotDetail';
import s from './styles.module.css';

// Icon + colour tone for the "Action taken" tile, keyed by the row's action.
const ACTION_META = {
	block: { Icon: ShieldAlertIcon, tone: 'critical' },
	challenge: { Icon: ShieldQuestionIcon, tone: 'caution' },
	log: { Icon: ShieldCheckIcon, tone: 'accent' },
};

// A Request Details row: fixed-width muted label + value (optional flag / copy).
// `flag` set to '' still draws Flag, which shows its globe for no country.
const DetailRow = ( { label, value, flag, copyable } ) => (
	<div className={ s.detailRow }>
		<span className={ s.detailLabel }>{ label }</span>
		<span className={ s.detailValue }>
			{ undefined !== flag && <Flag code={ flag } size={ 16 } /> }
			<span className={ s.detailText }>{ value || '—' }</span>
			{ copyable && value && <CopyButton text={ value } /> }
		</span>
	</div>
);

/**
 * Expanded Event log row detail (Figma 10595:233001). Two collapsible layers:
 * the panel itself (opened from the row chevron) and — inside it — the Coraza
 * rule groups, each an independently collapsible accordion. Sections: Matched
 * service, the matched OWASP/Coraza rule groups, and Request Details.
 * @param {Object} props
 * @param {Object} props.row Log Snapshots row view-model (carries `.raw`).
 */
export const LogSnapshotDetail = ( { row } ) => {
	const log = row.raw ?? {};
	const { groups, totalAnomaly } = useLogSnapshotDetail( log );
	const action = ACTION_META[ row.actionKey ] ?? ACTION_META.block;

	return (
		<div className={ s.panel }>
			<div className={ s.section }>
				<h3 className={ s.sectionTitle }>
					{ __( 'Matched service' ) }
				</h3>
				<div className={ s.matchedRow }>
					<div className={ `${ s.matchedItem } ${ s.divider }` }>
						<span className={ classNames( s.iconBox, s.accent ) }>
							<ShieldCheckIcon size={ 18 } />
						</span>
						<div className={ s.itemText }>
							<span className={ s.itemLabel }>
								{ __( 'Service' ) }
							</span>
							<span className={ s.itemValue }>
								{ row.service || '—' }
							</span>
						</div>
					</div>

					<div
						className={ classNames( s.matchedItem, {
							[ s.divider ]: groups.length > 0,
						} ) }
					>
						<span
							className={ classNames(
								s.iconBox,
								s[ action.tone ]
							) }
						>
							<action.Icon size={ 18 } />
						</span>
						<div className={ s.itemText }>
							<span className={ s.itemLabel }>
								{ __( 'Action taken' ) }
							</span>
							<span className={ s.itemValue }>
								{ row.actionLabel }
							</span>
						</div>
					</div>

					{ groups.length > 0 && (
						<div className={ s.matchedItem }>
							<span
								className={ classNames( s.iconBox, s.caution ) }
							>
								<ShieldAlertIcon size={ 18 } />
							</span>
							<div className={ s.itemText }>
								<span className={ s.itemLabel }>
									{ __( 'Security Details' ) }
								</span>
								<span className={ s.itemValue }>
									{ sprintf(
										/* translators: %d: total anomaly score */
										__( 'Total Anomaly Score: %d' ),
										totalAnomaly
									) }
								</span>
							</div>
						</div>
					) }
				</div>
			</div>

			{ groups.length > 0 && <OwaspMatches groups={ groups } /> }

			<div className={ s.section }>
				<h3 className={ s.sectionTitle }>
					{ __( 'Request Details' ) }
				</h3>
				<div className={ s.requestGrid }>
					<div className={ `${ s.requestCol } ${ s.divider }` }>
						<DetailRow
							label={ __( 'Trafficmind ID' ) }
							value={ log.request_id }
							copyable
						/>
						<DetailRow
							label={ __( 'IP address' ) }
							value={ log.remote_addr }
						/>
						<DetailRow
							label={ __( 'Country' ) }
							value={
								row.country ? row.countryName : __( 'Unknown' )
							}
							flag={ row.country ?? '' }
						/>
						<DetailRow
							label={ __( 'User agent' ) }
							value={ log.user_agent }
						/>
						<DetailRow label={ __( 'Host' ) } value={ log.host } />
					</div>
					<div className={ s.requestCol }>
						<DetailRow
							label={ __( 'Referer' ) }
							value={ log.referer }
							copyable
						/>
						<DetailRow
							label={ __( 'Method' ) }
							value={ log.request_method }
						/>
						<DetailRow label={ __( 'Path' ) } value={ log.uri } />
						<DetailRow
							label={ __( 'Query string' ) }
							value={ log.query_string }
						/>
						<DetailRow
							label={ __( 'HTTP Version' ) }
							value={ log.server_protocol }
						/>
					</div>
				</div>
			</div>
		</div>
	);
};
