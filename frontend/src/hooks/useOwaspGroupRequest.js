import { useEffect, useRef } from '@wordpress/element';
import { onOwaspGroupRequest } from 'lib/owaspRulesLink';

export const useOwaspGroupRequest = ( listener ) => {
	const latest = useRef( listener );
	latest.current = listener;

	useEffect(
		() => onOwaspGroupRequest( ( groupId ) => latest.current( groupId ) ),
		[]
	);
};
