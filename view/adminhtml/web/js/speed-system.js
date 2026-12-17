require([
    "jquery",
    "Magento_Ui/js/modal/alert",
    "mage/translate",
    "domReady!",
], function ($, alert, $t) {
    // Field ids are prefixed by section, which varies by merchant country
    // (payment_us_, payment_other_, payment_ ...), so match on the id suffix.
    const descriptorField = $('input[id$="speedBitcoinPayment_descriptor"]');
    const storeName = $("#store_name").val();
    if (descriptorField.val() === "Magento 2 Store For Speed Plugin" && storeName) {
        descriptorField.val("Payment to " + storeName);
    }

    const apiUrl = "https://api.tryspeed.com";
    const logo = $("#logo_img").val();

    // Show the Speed logo next to the "Logo" option of the checkout image setting.
    if (logo) {
        $('label[for$="speedBitcoinPayment_logsec1"]').html(
            $("<img>", {
                src: logo,
                alt: $t("Speed logo"),
                style: "height: 35px; width: 35px; position: relative; top: -7px; margin-right: 10px;",
            }),
        );
    }

    async function callWebhookValidator(publicId, privateId, url, mode) {
        try {
            $("body").loader("show");

            const authToken = btoa(publicId);
            const response = await fetch(apiUrl + "/webhooks/verify-secret", {
                method: "POST",
                headers: {
                    authorization: "Basic " + authToken,
                    "speed-version": "2022-10-15",
                    "Content-Type": "application/json",
                },
                body: JSON.stringify({
                    url: url,
                    secret: privateId,
                }),
            });

            const resStatus = response.status;
            const apiRes = await response.json();

            if (resStatus != 200) {
                const errorMessage =
                    apiRes && apiRes.errors && apiRes.errors[0] && apiRes.errors[0].message
                        ? String(apiRes.errors[0].message)
                        : $t("Unknown error occurred.");
                alert({
                    title: $t("Connection failed!"),
                    // Escape API-provided text: alert content is rendered as HTML.
                    content: $("<div>").text(errorMessage).html(),
                });
            } else {
                if (apiRes.exists) {
                    if (apiRes.status.toLowerCase() === "active") {
                        alert({
                            title: $t("Connection Successful!"),
                            content: $t(
                                "Your " +
                                    mode +
                                    " Speed Credentials are validated",
                            ),
                        });
                    } else {
                        alert({
                            title: $t("Connection failed!"),
                            content: $t(
                                "To mark an order as paid using a webhook, the Speed webhook endpoint URL needs to be activated",
                            ),
                        });
                    }
                } else {
                    alert({
                        title: $t("Connection failed!"),
                        content: $t(
                            "We could not find a matching webhook for the provided URL and signing secret. Please verify both and try again.",
                        ),
                    });
                }
            }
        } catch (error) {
            let errorMsg =
                error && error.message
                    ? error.message
                    : $t("Unknown error occurred.");
            alert({
                title: $t("Connection failed!"),
                content: $("<div>").text(errorMsg).html(),
            });
        } finally {
            $("body").loader("hide");
        }
    }

    window.speedLiveApiValidator = function () {
        let publicId = "",
            privateId = "";
        publicId = $(
            '[data-ui-id="text-groups-speedbitcoinpayment-fields-speed-live-pk-value"]',
        ).val();
        privateId = $(
            '[data-ui-id="text-groups-speedbitcoinpayment-fields-speed-live-sk-value"]',
        ).val();
        publicId = $.trim(publicId || "");
        privateId = $.trim(privateId || "");

        // Show inline field errors (prefix like payment_us_ varies by country).
        $('input[id$="speedBitcoinPayment_speed_live_pk"]').valid();
        $('input[id$="speedBitcoinPayment_speed_live_sk"]').valid();

        /* Basic field validation */
        var errors = [];

        if (!publicId) {
            errors.push($t("Please enter a Live Publishable Key."));
        }

        if (!privateId) {
            errors.push($t("Please enter a Webhook Live Signing Secret Key."));
        }

        if (errors.length > 0) {
            alert({
                title: $t("Connection failed!"),
                content: errors.join("<br/>"),
            });
            return false;
        }

        if (/^rk_live_/.test(publicId)) {
            callWebhookValidator(
                publicId,
                privateId,
                $("#speed_live_webhook_url").val(),
                "Live",
            );
        } else {
            alert({
                title: $t("Connection failed!"),
                content: $t(
                    "Please ensure that you have entered a valid Live Publishable Key.",
                ),
            });
        }
    };

    window.copyLiveSpeedWebhookUrl = function () {
        const elem = document.createElement("textarea");
        elem.value = $("#speed_live_webhook_url").val();
        document.body.appendChild(elem);
        elem.select();
        document.execCommand("copy");
        document.body.removeChild(elem);
        $(".webhook-live-url-success").removeClass("d-none");
        setTimeout(function () {
            $(".webhook-live-url-success").addClass("d-none");
        }, 700);
    };
});
