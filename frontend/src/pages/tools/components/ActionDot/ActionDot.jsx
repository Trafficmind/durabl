import { ACTION_DOT } from '../../constants';
import s from './styles.module.css';

const DOT_CLASS = {
	'dot-green': s.dotGreen,
	'dot-red': s.dotRed,
	'dot-yellow': s.dotYellow,
};

export const ActionDot = ( { action } ) => {
	const cfg = ACTION_DOT[ action ?? '' ] || ACTION_DOT.proxy;
	return (
		<span
			className={ `${ s.dot } ${ DOT_CLASS[ cfg.className ] }` }
			title={ cfg.tooltip }
			aria-label={ cfg.tooltip }
			role="img"
		/>
	);
};
