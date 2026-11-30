import classNames from 'classnames';
import { __ } from 'lib/i18n';
import { CheckLucideIcon, XIcon } from 'assets/icons';
import { InfoTooltip } from 'components/InfoTooltip';
import { boardStroke } from '../../../lib/iconStroke';
import styles from './styles.module.css';

const MARK_LABEL = { true: __( 'Passed' ), false: __( 'Failed' ) };

/**
 * The Compact board's compact check list (File access, Connectivity): a label
 * with an optional detail, its result on the right and a check or a cross. A
 * failed check that carries its error shows it in a tooltip. A neutral item (a
 * check still running or not tried) has no mark.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.items `{ key, label, detail?, text, ok, neutral?, error? }`
 */
export const StatusList = ( { items } ) => (
	<ul className={ styles.list }>
		{ items.map( ( item ) => {
			const Mark = item.ok ? CheckLucideIcon : XIcon;
			return (
				<li key={ item.key } className={ styles.item }>
					<span className={ styles.label }>
						{ item.label }
						{ item.detail && (
							<span className={ styles.detail }>
								{ item.detail }
							</span>
						) }
						{ item.error && (
							<InfoTooltip
								tooltip={ item.error }
								iconSize={ 16 }
							/>
						) }
					</span>
					<span
						className={ classNames(
							styles.result,
							! item.ok && ! item.neutral && styles.failed
						) }
					>
						{ item.text }
					</span>
					{ item.neutral ? (
						<span className={ styles.noMark } aria-hidden="true" />
					) : (
						<Mark
							size={ 16 }
							strokeWidth={ boardStroke( 16 ) }
							className={ classNames(
								styles.mark,
								! item.ok && styles.failed
							) }
							aria-label={ MARK_LABEL[ Boolean( item.ok ) ] }
							role="img"
						/>
					) }
				</li>
			);
		} ) }
	</ul>
);
