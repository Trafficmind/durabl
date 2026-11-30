import { useCrawlReportQuery } from 'hooks/useCrawlReportSource';
import {
	getAIReferralTraffic,
	getAIAllowedTrafficOverTime,
	getAIStatusCodesTraffic,
} from '@api';
import { queryKeys } from 'lib/queryKeys';

export const useAIReferralTrafficQuery = ( params ) => {
	return useCrawlReportQuery(
		queryKeys.aiReferralTraffic,
		getAIReferralTraffic,
		params
	);
};

export const useAIAllowedTrafficQuery = ( params ) => {
	return useCrawlReportQuery(
		queryKeys.aiAllowedTraffic,
		getAIAllowedTrafficOverTime,
		params
	);
};

export const useAIStatusCodesTrafficQuery = ( params ) => {
	return useCrawlReportQuery(
		queryKeys.aiStatusCodesTraffic,
		getAIStatusCodesTraffic,
		params
	);
};
