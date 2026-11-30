import classNames from 'classnames';
import styles from './styles.module.css';

/**
 * The WordPress card's wp-config.php constants: groups flowing down three
 * columns, each a small heading over its constants and their values.
 *
 * @param {Object}        props
 * @param {Array<Object>} props.groups `{ key, title, items: [{ key, label, text, muted }] }`
 */
export const ConstantsGrid = ( { groups } ) => (
	<div className={ styles.grid }>
		{ groups.map( ( group ) => (
			<div key={ group.key } className={ styles.group }>
				<p
					className={ styles.title }
					id={ `tm-constants-${ group.key }` }
				>
					{ group.title }
				</p>
				<ul
					className={ styles.list }
					aria-labelledby={ `tm-constants-${ group.key }` }
				>
					{ group.items.map( ( item ) => (
						<li key={ item.key } className={ styles.item }>
							<span className={ styles.name }>
								{ item.label }
							</span>
							<span
								className={ classNames(
									styles.value,
									item.muted && styles.muted
								) }
							>
								{ item.text }
							</span>
						</li>
					) ) }
				</ul>
			</div>
		) ) }
	</div>
);
