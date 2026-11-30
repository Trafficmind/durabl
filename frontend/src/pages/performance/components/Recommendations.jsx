import classNames from 'classnames';
import {
	CircleCheckIcon,
	CircleInfoIcon,
	TriangleAlertIcon,
} from 'assets/icons';
import { __, _n, sprintf } from 'lib/i18n';
import { DataTable } from 'components/DataTable';
import { getAuditSeverity } from '../constants';
import { useRecommendations } from '../hooks/useRecommendations';
import styles from '../performance.module.css';

// Average and poor share the board's triangle and differ in colour, so each
// icon also carries its severity as text for assistive technology.
const REC_SEVERITY = {
	good: {
		Icon: CircleCheckIcon,
		toneClass: styles.recIconGood,
		label: __( 'Passed' ),
	},
	info: {
		Icon: CircleInfoIcon,
		toneClass: styles.recIconInfo,
		label: __( 'Informative' ),
	},
	average: {
		Icon: TriangleAlertIcon,
		toneClass: styles.recIconAverage,
		label: __( 'Needs improvement' ),
	},
	poor: {
		Icon: TriangleAlertIcon,
		toneClass: styles.recIconPoor,
		label: __( 'Poor' ),
	},
};

function Recommendations( { audits } ) {
	const { total, rows, pagination } = useRecommendations( audits );

	const columns = [
		{
			key: 'description',
			header: __( 'Opportunity' ),
			className: styles.recColDesc,
			render: ( op ) => {
				const { Icon, toneClass, label } =
					REC_SEVERITY[ getAuditSeverity( op.score ) ];

				return (
					<>
						<span
							role="img"
							aria-label={ label }
							className={ classNames(
								styles.recIcon,
								toneClass
							) }
						>
							<Icon size={ 20 } strokeWidth={ 1.3 } />
						</span>
						<span className={ styles.recItemTitle }>
							{ op.title }
						</span>
					</>
				);
			},
		},
		{
			key: 'recommendations',
			header: __( 'Details' ),
			className: styles.recColRec,
			cellClassName: styles.recColRecBody,
			render: ( op ) => op.description || op.displayValue || '—',
		},
	];

	return (
		<DataTable
			title={ __( 'Recommendations' ) }
			subtitle={ sprintf(
				/* translators: %d: number of performance opportunities. */
				_n( '%d opportunity found', '%d opportunities found', total ),
				total
			) }
			boxed
			rounded
			divided={ false }
			variant="relaxed"
			rowsDivided
			// The head's and the rows' rules run to the box's sides.
			rulesToEdges
			columns={ columns }
			rows={ rows }
			pagination={ pagination }
			getRowKey={ ( op ) => op.id }
			emptyLabel={ __( 'No opportunities found' ) }
		/>
	);
}

export default Recommendations;
