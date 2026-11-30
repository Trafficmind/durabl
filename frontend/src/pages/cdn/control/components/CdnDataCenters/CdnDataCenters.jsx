import { __ } from 'lib/i18n';
import classNames from 'classnames';

import { PageCard } from 'components/PageCard';
import { Badge, BadgeTones } from 'components/Badge';
import { Flag } from 'components/Flag';
import { NoData } from 'components/NoData';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useCdnDataCenters } from './hooks/useCdnDataCenters';

import cdnStyles from '../../../cdn.module.css';
import styles from './styles.module.css';

// A row of data-center tiles, not row/column data, so it doesn't fit the
// shared DataTable's columnar model — reusing its NoData/height convention
// directly gives the empty state a real size instead of collapsing to one
// line. Sized to roughly one tile row rather than DataTable's 250px default,
// since this is a compact widget, not a full table.
const EMPTY_HEIGHT = 100;

// `status` is the storage's per-data-center boolean; anything else is unknown.
const STATUS_BADGES = {
	true: {
		tone: BadgeTones.SUCCESS,
		className: cdnStyles.badgeSuccess,
		label: __( 'Up to date' ),
	},
	false: {
		tone: BadgeTones.CRITICAL,
		className: cdnStyles.badgeCritical,
		label: __( 'Failed' ),
	},
	unknown: { tone: BadgeTones.SILVER, label: __( 'Unknown' ) },
};

const EMPTY_LABEL = {
	loading: __( 'Loading…' ),
	empty: __( 'No data centers to display' ),
};

const StatusBadge = ( { status } ) => {
	const badge =
		STATUS_BADGES[ typeof status === 'boolean' ? status : 'unknown' ];
	return (
		<Badge
			tone={ badge.tone }
			className={ classNames( cdnStyles.badge, badge.className ) }
		>
			{ badge.label }
		</Badge>
	);
};

export const CdnDataCenters = () => {
	const { loading, isError, rows } = useCdnDataCenters();

	return (
		<PageCard
			contentClassName={ styles.card }
			title={ __( 'Data center status' ) }
			subtitle={ __( 'File synchronization status' ) }
			subtitleClassName={ styles.subtitle }
			divided={ false }
		>
			{ /* One empty surface, three states. The failed read used to get a
			     red line of its own *above* a suppressed `NoData`, which made
			     this the only card on the page answering a failure with prose
			     instead of the shared empty state — and said it twice over,
			     since the page banner already carries the reason. */ }
			{ ! rows.length || isError ? (
				<NoData
					height={ EMPTY_HEIGHT }
					unavailable={ isError }
					isLoading={ loading }
					label={ EMPTY_LABEL[ loading ? 'loading' : 'empty' ] }
				/>
			) : null }

			{ ! loading && rows.length && ! isError ? (
				<div className={ styles.grid }>
					{ rows.map( ( row ) => (
						<div key={ row.key } className={ styles.dcCard }>
							<Flag
								code={ row.country }
								size={ 22 }
								className={ styles.flag }
							/>
							<div className={ styles.dcInfo }>
								<TruncatedLabel
									bare
									className={ styles.dcName }
									text={ row.label }
								/>
								<StatusBadge status={ row.status } />
								<span className={ styles.dcTime }>
									{ row.refreshTime }
								</span>
							</div>
						</div>
					) ) }
				</div>
			) : null }
		</PageCard>
	);
};
