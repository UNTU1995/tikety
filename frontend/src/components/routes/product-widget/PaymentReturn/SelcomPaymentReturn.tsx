import {useEffect, useRef, useState} from "react";
import {useNavigate, useParams} from "react-router";
import {useQueryClient} from "@tanstack/react-query";
import {t} from "@lingui/macro";
import {useGetSelcomPaymentStatus} from "../../../../queries/useGetSelcomPaymentStatus.ts";
import {GET_ORDER_PUBLIC_QUERY_KEY} from "../../../../queries/useGetOrderPublic.ts";
import {CheckoutContent} from "../../../layouts/Checkout/CheckoutContent";
import {HomepageInfoMessage} from "../../../common/HomepageInfoMessage";
import {eventCheckoutPath} from "../../../../utilites/urlHelper.ts";
import {showError} from "../../../../utilites/notifications.tsx";
import {isSsr} from "../../../../utilites/helpers.ts";
import {AnalyticsEvents, trackEvent} from "../../../../utilites/analytics.ts";
import {Order} from "../../../../types.ts";
import classes from './PaymentReturn.module.scss';

const POLL_INTERVAL_MS = 3000;
const MAX_POLL_DURATION_MS = 180000;

interface SelcomPaymentReturnProps {
    order?: Order;
}

/**
 * Selcom redirects the buyer back to the checkout once they have paid. The payment is confirmed
 * asynchronously via a webhook, so we poll the Selcom status endpoint until the payment is
 * confirmed (or cancelled) before sending the buyer on to their order summary.
 */
export const SelcomPaymentReturn = ({order}: SelcomPaymentReturnProps) => {
    const {eventId, orderShortId} = useParams();
    const navigate = useNavigate();
    const queryClient = useQueryClient();
    const [shouldPoll, setShouldPoll] = useState(true);
    const [hasTimedOut, setHasTimedOut] = useState(false);
    const hasTrackedPurchase = useRef(false);
    const {data: selcomStatus} = useGetSelcomPaymentStatus(eventId, orderShortId, shouldPoll, POLL_INTERVAL_MS);

    useEffect(() => {
        const timeout = setTimeout(() => {
            setShouldPoll(false);
            setHasTimedOut(true);
        }, MAX_POLL_DURATION_MS);

        return () => clearTimeout(timeout);
    }, []);

    useEffect(() => {
        const paymentStatus = selcomStatus?.payment_status;

        if (isSsr() || !paymentStatus) {
            return;
        }

        if (paymentStatus === 'COMPLETED') {
            setShouldPoll(false);

            if (!hasTrackedPurchase.current) {
                hasTrackedPurchase.current = true;
                const totalCents = Math.round((order?.total_gross || 0) * 100);
                trackEvent(AnalyticsEvents.PURCHASE_COMPLETED_PAID, {value: totalCents});
            }

            queryClient.invalidateQueries({queryKey: [GET_ORDER_PUBLIC_QUERY_KEY]});
            navigate(eventCheckoutPath(eventId, orderShortId, 'summary'));
            return;
        }

        if (paymentStatus === 'CANCELLED') {
            setShouldPoll(false);
            showError(t`Your payment was cancelled or could not be completed. Please try again.`);
            navigate(eventCheckoutPath(eventId, orderShortId, 'payment') + '?payment_failed=true');
        }
    }, [selcomStatus?.payment_status]);

    return (
        <CheckoutContent>
            <div className={classes.container}>
                {!hasTimedOut && (
                    <HomepageInfoMessage
                        status="processing"
                        message={t`We're confirming your payment with Selcom. This should only take a few moments...`}
                        subtitle={t`Please don't close this page.`}
                    />
                )}

                {hasTimedOut && (
                    <HomepageInfoMessage
                        status="error"
                        message={t`We were unable to confirm your payment.`}
                        subtitle={t`If you have already paid, your order will be updated automatically. Otherwise, please try again or contact support.`}
                        link={eventCheckoutPath(eventId, orderShortId, 'payment')}
                        linkText={t`Try again`}
                    />
                )}
            </div>
        </CheckoutContent>
    );
}
