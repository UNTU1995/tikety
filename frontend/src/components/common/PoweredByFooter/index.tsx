import {t, Trans} from "@lingui/macro";
import classes from "./FloatingPoweredBy.module.scss";
import classNames from "classnames";
import React, {useMemo} from "react";
import {iHavePurchasedALicence, isHiEvents} from "../../../utilites/helpers.ts";
import {getConfig} from "../../../utilites/config.ts";
import {BRAND_APP_NAME} from "../../../constants/brand.ts";

/**
 * (c) Hi.Events Ltd 2025
 *
 * PLEASE NOTE:
 *
 * Hi.Events is licensed under the GNU Affero General Public License (AGPL) version 3.
 *
 * You can find the full license text at: https://github.com/HiEventsDev/hi.events/blob/main/LICENCE
 *
 * In accordance with Section 7(b) of the AGPL, you must retain the "Powered by Hi.Events" notice.
 *
 * If you wish to remove this notice, a commercial license is available at: https://hi.events/licensing
 *
 * Tikety note: Section 7(b) permits rewording the attribution, so it reads
 * "Powered by Tikety, based on Hi.Events". The hyperlink to https://hi.events is
 * REQUIRED and must not be removed or repointed without a commercial licence.
 */
export const PoweredByFooter = (
    props: React.DetailedHTMLProps<React.HTMLAttributes<HTMLDivElement>, HTMLDivElement>
) => {
    if (iHavePurchasedALicence()) {
        return <></>;
    }

    const link = useMemo(() => {
        let host = getConfig("VITE_FRONTEND_URL") ?? "unknown";
        let medium = "app";

        if (typeof window !== "undefined" && window.location) {
            host = window.location.hostname;
            medium = window.location.pathname.includes("/widget") ? "widget" : "app";
        }

        const url = new URL("https://hi.events");
        url.searchParams.set("utm_source", "app-powered-by-footer");
        url.searchParams.set("utm_medium", isHiEvents() ? medium : 'self-hosted-' + medium);
        url.searchParams.set("utm_campaign", "powered-by");
        url.searchParams.set("utm_content", isHiEvents() ? "hi.events" : host);

        return url.toString();
    }, []);

    const appName = getConfig("VITE_APP_NAME", BRAND_APP_NAME);
    const attributionLinkTitle = t`Effortlessly manage events and sell tickets online with Hi.Events`;

    const footerContent = isHiEvents() ? (
        <>
            {t`Planning an event?`}{" "}
            <a
                href={`${link}`}
                target="_blank"
                className={classes.ctaLink}
                title={"Effortlessly manage events and sell tickets online with Hi.Events"}
            >
                {t`Try Hi.Events Free`}
            </a>
        </>
    ) : (
        <>
            <Trans>
                Powered by {appName}, based on{" "}
                <a
                    href={link}
                    target="_blank"
                    rel="noopener noreferrer"
                    title={attributionLinkTitle}
                >
                    Hi.Events
                </a>
            </Trans>{" "}
            🚀
        </>
    );

    return (
        <div {...props} className={classNames(classes.poweredBy, props.className)}>
            <div className={classes.poweredByText}>
                {footerContent}
            </div>
        </div>
    );
}
