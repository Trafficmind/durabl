import { __ } from 'lib/i18n';
import { XIcon } from 'assets/icons';
import { Dialog } from 'components/Dialog';
import { IconButton } from 'components/IconButton';
import { NoData } from 'components/NoData';
import styles from './styles.module.css';

/**
 * The log of a backup or a replacement: one timestamped line per event, oldest
 * first, with the event's details under it.
 *
 * @param {Object}   props
 * @param {boolean}  props.open
 * @param {string}   props.title
 * @param {string}   [props.subtitle] which backup or replacement it is
 * @param {Object[]} props.events     `{ key, at, time, event, details[] }`
 * @param {boolean}  props.isLoading
 * @param {boolean}  props.isError
 * @param {Function} props.onClose
 */
export const LogDialog = ( {
	open,
	title,
	subtitle,
	events,
	isLoading,
	isError,
	onClose,
} ) => (
	<Dialog
		open={ open }
		onClose={ onClose }
		width="100%"
		maxWidth={ 640 }
		label={ title }
	>
		<div className={ styles.dialog }>
			<div className={ styles.head }>
				<span className={ styles.heading }>
					<span className={ styles.title }>{ title }</span>
					{ subtitle && (
						<span className={ styles.subtitle }>{ subtitle }</span>
					) }
				</span>
				<IconButton label={ __( 'Close' ) } onClick={ onClose }>
					<XIcon />
				</IconButton>
			</div>
			{ events.length ? (
				<ol className={ styles.lines }>
					{ events.map( ( line ) => (
						<li key={ line.key } className={ styles.line }>
							<time
								className={ styles.time }
								dateTime={ line.at }
							>
								{ line.time }
							</time>
							<span className={ styles.body }>
								<span>{ line.event }</span>
								{ line.details.map( ( detail ) => (
									<span
										key={ detail }
										className={ styles.detail }
									>
										{ detail }
									</span>
								) ) }
							</span>
						</li>
					) ) }
				</ol>
			) : (
				<NoData
					height={ 160 }
					isLoading={ isLoading }
					unavailable={ isError }
				/>
			) }
		</div>
	</Dialog>
);
