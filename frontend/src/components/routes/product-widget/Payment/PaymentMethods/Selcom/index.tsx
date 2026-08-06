import {useEffect} from "react";
import {useParams} from "react-router";
import {Alert, Text, TextInput} from "@mantine/core";
import {useForm} from "@mantine/form";
import {IconCreditCard, IconDeviceMobile} from "@tabler/icons-react";
import {t, Trans} from "@lingui/macro";
import {Card} from "../../../../../common/Card";
import {useCreateSelcomCheckout} from "../../../../../../mutations/useCreateSelcomCheckout.ts";
import {useFormErrorResponseHandler} from "../../../../../../hooks/useFormErrorResponseHandler.tsx";
import {showError} from "../../../../../../utilites/notifications.tsx";
import {isSsr} from "../../../../../../utilites/helpers.ts";
import classes from './Selcom.module.scss';

interface SelcomPaymentMethodProps {
    setSubmitHandler: (submitHandler: () => () => Promise<void>) => void;
}

const TANZANIAN_PHONE_PATTERN = /^(?:\+?255|0)[67]\d{8}$/;

const normalizePhoneNumber = (phone: string) => phone.replace(/[\s\-()]/g, '');

export const SelcomPaymentMethod = ({setSubmitHandler}: SelcomPaymentMethodProps) => {
    const {eventId, orderShortId} = useParams();
    const createSelcomCheckoutMutation = useCreateSelcomCheckout();
    const formErrorHandler = useFormErrorResponseHandler();

    const form = useForm({
        initialValues: {
            phone: '',
        },
        validate: {
            phone: (value) => {
                if (!value || value.trim() === '') {
                    return null;
                }

                return TANZANIAN_PHONE_PATTERN.test(normalizePhoneNumber(value))
                    ? null
                    : t`Please enter a valid Tanzanian mobile number, e.g. 0754 123 456 or 255754123456`;
            },
        },
    });

    const mobileMoneyProviders = [
        t`M-Pesa`,
        t`Mixx by Yas (Tigo Pesa)`,
        t`Airtel Money`,
        t`HaloPesa`,
    ];

    const handleSubmit = async () => {
        if (form.validate().hasErrors) {
            return;
        }

        const phone = normalizePhoneNumber(form.values.phone);

        try {
            const checkout = await createSelcomCheckoutMutation.mutateAsync({
                eventId,
                orderShortId,
                checkoutData: {
                    phone: phone === '' ? null : phone,
                },
            });

            if (!checkout?.payment_gateway_url) {
                showError(t`We could not start your Selcom payment. Please try again.`);
                return;
            }

            if (!isSsr() && typeof window !== 'undefined') {
                window.location.href = checkout.payment_gateway_url;
            }
        } catch (error: any) {
            if (error?.response?.data?.message) {
                showError(error.response.data.message);
                return;
            }

            formErrorHandler(form, error, t`We could not start your Selcom payment. Please try again.`);
        }
    };

    useEffect(() => {
        if (setSubmitHandler) {
            setSubmitHandler(() => handleSubmit);
        }
    }, [setSubmitHandler, form.values.phone]);

    return (
        <div className={classes.container}>
            <h2 className={classes.heading}>{t`Pay with Selcom`}</h2>
            <Card>
                <Text size="sm">
                    <Trans>
                        You'll be taken to Selcom's secure checkout to complete your payment with mobile money or a
                        debit/credit card. Once payment is confirmed you'll be brought back to your order.
                    </Trans>
                </Text>

                <ul className={classes.providerList}>
                    {mobileMoneyProviders.map((provider) => (
                        <li key={provider} className={classes.providerItem}>
                            <IconDeviceMobile size={14}/>
                            {provider}
                        </li>
                    ))}
                    <li className={classes.providerItem}>
                        <IconCreditCard size={14}/>
                        {t`Visa & Mastercard`}
                    </li>
                </ul>

                <TextInput
                    className={classes.phoneField}
                    label={t`Mobile money number (optional)`}
                    description={t`Enter the number you'll pay from, e.g. 0754 123 456 or 255754123456. You can also enter it on the Selcom checkout page.`}
                    placeholder="0754 123 456"
                    inputMode="tel"
                    {...form.getInputProps('phone')}
                />

                {createSelcomCheckoutMutation.isPending && (
                    <Alert mt="md" color="blue">
                        {t`Redirecting you to Selcom's secure checkout...`}
                    </Alert>
                )}
            </Card>
        </div>
    );
};
