import {useMutation} from "@tanstack/react-query";
import {IdParam, SelcomCheckout} from "../types.ts";
import {CreateSelcomCheckoutPayload, orderClientPublic} from "../api/order.client.ts";

export const useCreateSelcomCheckout = () => {
    return useMutation<SelcomCheckout, unknown, {
        eventId: IdParam,
        orderShortId: IdParam,
        checkoutData?: CreateSelcomCheckoutPayload,
    }>({
        mutationFn: ({eventId, orderShortId, checkoutData}) => orderClientPublic.createSelcomCheckout(
            eventId,
            orderShortId,
            checkoutData,
        ),
    });
}
