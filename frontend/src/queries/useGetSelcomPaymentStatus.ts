import {useQuery} from "@tanstack/react-query";
import {orderClientPublic} from "../api/order.client.ts";
import {IdParam, SelcomPaymentStatusResponse} from "../types.ts";

export const GET_SELCOM_PAYMENT_STATUS_PUBLIC_QUERY_KEY = 'getSelcomPaymentStatusPublic';

export const useGetSelcomPaymentStatus = (
    eventId: IdParam,
    orderShortId: IdParam,
    enabled: boolean,
    refetchInterval: number | false = false,
) => {
    return useQuery<SelcomPaymentStatusResponse>({
        queryKey: [GET_SELCOM_PAYMENT_STATUS_PUBLIC_QUERY_KEY, eventId, orderShortId],

        queryFn: () => orderClientPublic.getSelcomPaymentStatus(eventId, orderShortId),

        enabled: enabled,
        refetchInterval: refetchInterval,
        refetchOnWindowFocus: false,
        gcTime: 0,
        staleTime: 0,
        retry: false,
    });
}
