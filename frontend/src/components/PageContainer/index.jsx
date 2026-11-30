import classNames from 'classnames';
import { forwardRef } from '@wordpress/element';

import styles from './styles.module.css';

// The ref reaches the element, as for a form drawn as the container
// (`as="form"`) whose refused save focuses its first invalid field.
export const PageContainer = forwardRef(
	(
		{
			as: Tag = 'div',
			children,
			className,
			direction = 'row',
			align = 'start',
			basis,
			wrap = 'nowrap',
			...props
		},
		ref
	) => {
		return (
			<Tag
				ref={ ref }
				className={ classNames(
					styles.pageContainer,
					className,
					styles[ direction ],
					styles[ `align-${ align }` ]
				) }
				style={ {
					flexBasis: basis,
					flexWrap: wrap,
				} }
				{ ...props }
			>
				{ children }
			</Tag>
		);
	}
);
