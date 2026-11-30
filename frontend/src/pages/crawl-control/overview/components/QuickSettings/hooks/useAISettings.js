import { useCallback } from '@wordpress/element';
import {
	useCrawlDomainQuery,
	useSwitchMarkdownMutation,
} from '../../../hooks/useDomainApi';
import {
	useRobotsStatusQuery,
	useSwitchRobotsPolicyMutation,
} from '../../../../hooks/useRobotsApi';
import {
	crawlEdgeConfiguration,
	robotsConfiguration,
} from '../../../../edgeConfiguration';

export const useAISettings = () => {
	const domainQuery = useCrawlDomainQuery();
	const robotsQuery = useRobotsStatusQuery( { domainId: null } );
	const markdownMutation = useSwitchMarkdownMutation();
	const policyMutation = useSwitchRobotsPolicyMutation();
	const markdownState = crawlEdgeConfiguration(
		domainQuery,
		'markdown_enabled',
		[],
		{ saving: markdownMutation.isPending }
	);
	const policyState = robotsConfiguration( robotsQuery, {
		saving: policyMutation.isPending,
	} );

	const handleMarkdownToggle = useCallback( () => {
		if ( markdownMutation.isPending || markdownState.disabled ) {
			return;
		}
		markdownMutation.mutate( { domainId: null } );
	}, [ markdownState.disabled, markdownMutation ] );

	const handlePolicyToggle = useCallback( () => {
		if ( policyMutation.isPending || policyState.disabled ) {
			return;
		}
		policyMutation.mutate( {
			domainId: null,
			status: ! policyState.value,
		} );
	}, [ policyState.value, policyState.disabled, policyMutation ] );

	return {
		markdown: markdownState.value,
		isMarkdownToggling:
			markdownMutation.isPending || markdownState.disabled,
		handleMarkdownToggle,
		policyEnabled: policyState.value,
		isPolicyToggling: policyMutation.isPending || policyState.disabled,
		handlePolicyToggle,
	};
};
