define([
  "jquery",
  "mage/url",
  "Magento_Checkout/js/model/quote",
  "Magento_Checkout/js/action/place-order",
  "Magento_Checkout/js/model/full-screen-loader",
  "Magento_Checkout/js/view/payment/default",
  "mage/translate",
  "Magento_CheckoutAgreements/js/model/agreement-validator",
  "Magento_CheckoutAgreements/js/model/agreements-assigner",
  "domReady!",
], function (
  $,
  urlMaker,
  quote,
  placeOrderAction,
  fullScreenLoader,
  Component,
  $t,
  agreementValidator,
  agreementsAssigner
) {
  "use strict";

  return Component.extend({
    defaults: {
      self: this,
      template: "Tryspeed_BitcoinPayment/payment/form",
      code: "speedBitcoinPayment",
      logoImage: null,
      logoStyle: null,
    },

    webhookValidated: null,

    // Incremented per webhook check; callbacks of superseded checks are ignored.
    webhookCheckGeneration: 0,

    initObservable: function () {
      this._super().observe(["logoImage", "shouldDisplayImage"]);

      var self = this;
      var currentTotals = quote.totals();
      var currentBillingAddress = quote.billingAddress();
      var currentShippingAddress = quote.shippingAddress();

      quote.paymentMethod.subscribe(function (method) {
        if (method && method.method === self.getCode()) {
          self.validateWebhook();
        }
      });

      if (
        quote.paymentMethod() &&
        quote.paymentMethod().method === this.getCode()
      ) {
        this.validateWebhook();
      }

      quote.billingAddress.subscribe(function (address) {
        if (!address) return;
        if (self.isAddressSame(address, currentBillingAddress)) return;
        currentBillingAddress = address;
      });

      quote.shippingAddress.subscribe(function (address) {
        if (!address) return;
        if (self.isAddressSame(address, currentShippingAddress)) return;
        currentShippingAddress = address;
      });

      quote.totals.subscribe(function (totals) {
        var newSegs = (totals && totals.total_segments) || [];
        var oldSegs = (currentTotals && currentTotals.total_segments) || [];
        if (JSON.stringify(newSegs) === JSON.stringify(oldSegs)) return;
        currentTotals = totals;
      });

      this.logoImage(
        window.checkoutConfig.payment.speedBitcoinPayment.logoImage
      );
      this.shouldDisplayImage(
        window.checkoutConfig.payment.speedBitcoinPayment.logoDisplay == 1
      );

      self.isPlaceOrderActionAllowed(false);

      return this;
    },

    isStillSelected: function () {
      return (
        quote.paymentMethod() && quote.paymentMethod().method === this.getCode()
      );
    },

    selectPaymentMethod: function () {
      this._super();
      this.validateWebhook();
      return true;
    },

    isAddressSame: function (address1, address2) {
      var a = this.stringifyAddress(address1);
      var b = this.stringifyAddress(address2);
      return a == b;
    },

    showHideLogo: function (flag) {
      if (flag == 1) $("#image-container").show();
      else $("#image-container").hide();
    },

    getPaymentDescription: function () {
      return window.checkoutConfig.payment.speedBitcoinPayment.description;
    },

    stringifyAddress: function (address) {
      if (!address) return null;
      return JSON.stringify({
        countryId: address.countryId || "",
        region: address.region || "",
        city: address.city || "",
        postcode: address.postcode || "",
      });
    },

    validateWebhook: function () {
      var self = this;
      var generation = ++self.webhookCheckGeneration;
      var isCurrent = function () {
        return generation === self.webhookCheckGeneration && self.isStillSelected();
      };

      self.webhookValidated = null;
      self.isPlaceOrderActionAllowed(false);

      $.ajax({
        url: urlMaker.build("tryspeed/webhook/check"),
        type: "GET",
        showLoader: true,
        timeout: 10000,

        success: function (response) {
          if (!isCurrent()) return;

          if (!response.active) {
            self.webhookValidated = false;

            self.messageContainer.addErrorMessage({
              message: $t(
                "Speed Bitcoin Payment method is currently unavailable. Please choose a different payment option."
              ),
            });

            self.isPlaceOrderActionAllowed(false);
            return;
          }

          self.webhookValidated = true;
          self.isPlaceOrderActionAllowed(true);
        },

        error: function () {
          if (!isCurrent()) return;

          self.webhookValidated = false;

          self.messageContainer.addErrorMessage({
            message: $t("Unable to validate Webhook. Please try again."),
          });

          if (typeof self.deselectPaymentMethod === "function") {
            self.deselectPaymentMethod();
          } else {
            quote.paymentMethod(null);
          }

          self.isPlaceOrderActionAllowed(false);
        },
      });
    },

    placeCheckoutOrder: function () {
      var self = this;

      if (!this.isStillSelected()) {
        this.messageContainer.addErrorMessage({
          message: $t("Please select Speed Bitcoin Payment."),
        });
        self.isPlaceOrderActionAllowed(false);
        return false;
      }

      if (this.webhookValidated === false) {
        this.messageContainer.addErrorMessage({
          message: $t(
            "Speed Bitcoin Payment method is currently unavailable. Please choose a different payment option."
          ),
        });
        return false;
      }

      if (this.webhookValidated === null) {
        return false; // still validating
      }

      if (!agreementValidator.validate()) {
        return false;
      }

      var paymentData = self.getData();

      try {
        if (
          agreementsAssigner &&
          typeof agreementsAssigner.assign === "function"
        ) {
          agreementsAssigner.assign(paymentData);
        } else if (typeof agreementsAssigner === "function") {
          agreementsAssigner(paymentData);
        }
      } catch (e) {
        console.error("Agreement assigner error:", e);
      }

      this.isPlaceOrderActionAllowed(false);
      fullScreenLoader.startLoader();

      // Amount and currency are determined server-side from the placed order.
      var postdata = {
        form_key: window.checkoutConfig.formKey,
      };

      placeOrderAction(paymentData, self.messageContainer)
        .done(function () {
          $.ajax({
            url: urlMaker.build("tryspeed/payment"),
            type: "POST",
            data: postdata,
            dataType: "json",
            showLoader: true,
            success: function (response) {
              fullScreenLoader.stopLoader();
              if (response && response.redirect_url) {
                window.location.href = response.redirect_url;
                return;
              }
              self.messageContainer.addErrorMessage({
                message:
                  (response && response.message) ||
                  $t("Payment redirection failed."),
              });
            },
            error: function () {
              fullScreenLoader.stopLoader();
              self.messageContainer.addErrorMessage({
                message: $t("Payment redirection failed."),
              });
            },
          }).always(function () {
            self.isPlaceOrderActionAllowed(true);
          });
        })
        .fail(function () {
          fullScreenLoader.stopLoader();
          self.isPlaceOrderActionAllowed(true);
        });

      return false;
    },

    showError: function (message, element) {
      if (element && element.scrollIntoView) {
        element.scrollIntoView({ behavior: "smooth", block: "center" });
      }
      this.messageContainer.addErrorMessage({ message: message });
    },
  });
});
