import { Button } from 'components/Button';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useDetectedSourceRow } from './hooks/useDetectedSourceRow';
import styles from './styles.module.css';

/**
 * One detected source in the "Detected sources" panel (Settings design): its
 * address and the pages it was reported on, then its actions. Pure render:
 * the logic is `useDetectedSourceRow`.
 *
 * @param {Object}   props
 * @param {Object}   props.source    the listed source
 * @param {string}   props.directive the CSP row it is listed under
 * @param {boolean}  props.dirty     whether the CSP form holds an edit
 * @param {boolean}  props.busy      whether an action is in flight
 * @param {Function} props.onAction  `( action, source )`
 * @param {Function} props.onOpen    opens the source's screen, by id
 */
export const DetectedSourceRow = ( props ) => {
	const row = useDetectedSourceRow( props );
	const [ before, , after ] = row.pages;

	return (
		<li className={ styles.row } data-source-id={ props.source.id }>
			<div className={ styles.text }>
				<TruncatedLabel
					bare
					className={ styles.source }
					text={ props.source.source }
				/>
				<span className={ styles.pages }>
					{ before }
					{ row.others && (
						<span data-others="">
							<Button
								variant="link"
								size="sm"
								className={ styles.others }
								ariaLabel={ row.othersLabel }
								onClick={ row.onOthers }
							>
								{ row.others }
							</Button>
						</span>
					) }
					{ after }
				</span>
			</div>
			<div className={ styles.actions }>
				{ row.actions.map( ( action ) => (
					<span key={ action.action } data-action={ action.action }>
						<Button
							variant={ action.variant }
							size="sm"
							ariaLabel={ action.ariaLabel }
							disabled={ action.disabled }
							onClick={ action.onClick }
						>
							{ action.label }
						</Button>
					</span>
				) ) }
			</div>
		</li>
	);
};
