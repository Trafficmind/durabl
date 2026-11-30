import { __ } from 'lib/i18n';
import { ChevronLeftIcon, XIcon } from 'assets/icons';
import { Button } from 'components/Button';
import ErrorBanner from 'components/ErrorBanner';
import { IconButton } from 'components/IconButton';
import { NoData } from 'components/NoData';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useSourcePagesScreen } from './hooks/useSourcePagesScreen';
import styles from './styles.module.css';

/**
 * One detected source's screen in the "Detected sources" panel (Settings
 * design, Detected sources → source pages): the link back to the list level
 * with the close button, the source with its CSP row and page count, every
 * page in a scrolling list under them, and its actions pinned at the foot. Pure render: the
 * logic is `useSourcePagesScreen`.
 *
 * @param {Object}   props
 * @param {number}   props.id        the source's id
 * @param {boolean}  props.dirty     whether the CSP form holds an edit
 * @param {boolean}  props.busy      whether an action is in flight
 * @param {Function} props.onAction  `( action, source )`
 * @param {Function} props.onBack    returns to the list
 * @param {Function} props.onMissing returns to the list, read again
 * @param {Function} props.onClose   closes the panel
 */
export const SourcePagesScreen = ( {
	id,
	dirty,
	busy,
	onAction,
	onBack,
	onMissing,
	onClose,
} ) => {
	const screen = useSourcePagesScreen( {
		id,
		dirty,
		busy,
		onAction,
		onMissing,
	} );

	return (
		<>
			<div className={ styles.head }>
				<button
					ref={ screen.backRef }
					type="button"
					className={ styles.back }
					onClick={ onBack }
				>
					<ChevronLeftIcon size={ 20 } strokeWidth={ 1.5 } />
					{ __( 'Detected sources' ) }
				</button>
				<IconButton label={ __( 'Close' ) } onClick={ onClose }>
					<XIcon size={ 20 } />
				</IconButton>
			</div>
			{ screen.source && (
				<div className={ styles.heading }>
					<h2 className={ styles.title }>
						<TruncatedLabel
							bare
							className={ styles.titleText }
							text={ screen.source.source }
						/>
					</h2>
					<p className={ styles.requested }>{ screen.requested }</p>
				</div>
			) }
			<div className={ styles.body }>
				{ screen.error && (
					<ErrorBanner
						error={ screen.error }
						onRetry={ screen.onRetry }
						flush
					/>
				) }
				{ screen.source?.pages.length ? (
					<ul className={ styles.pages }>
						{ screen.source.pages.map( ( page ) => (
							<li key={ page } className={ styles.page }>
								<TruncatedLabel
									bare
									className={ styles.pageText }
									text={ page }
								/>
							</li>
						) ) }
					</ul>
				) : (
					! screen.error && (
						<div>
							<NoData height={ 120 } label={ screen.emptyText } />
						</div>
					)
				) }
			</div>
			<div className={ styles.footer }>
				{ screen.actions.map( ( action ) => (
					<Button
						key={ action.action }
						variant={ action.variant }
						disabled={ action.disabled }
						onClick={ action.onClick }
					>
						{ action.label }
					</Button>
				) ) }
			</div>
		</>
	);
};
