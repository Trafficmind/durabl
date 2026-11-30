import { http } from './http';

const R = '/challenge-settings';

export const getChallengeSettings = () => http.get( R );

export const updateChallengeSettings = ( data ) => http.put( R, data );
