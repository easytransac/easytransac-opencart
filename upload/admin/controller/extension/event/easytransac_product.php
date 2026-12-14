<?php
class ControllerExtensionEventEasytransacProduct extends Controller {
    private function buildTabTrigger(string $label, bool $use_button = false): string {
        $label = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');

        if ($use_button) {
            return '<li class="nav-item" role="presentation"><button type="button" data-bs-toggle="tab" data-bs-target="#tab-easytransac" class="nav-link" aria-selected="false" role="tab">' . $label . '</button></li>';
        }

        return '<li class="nav-item" role="presentation"><a href="javascript:void(0);" data-toggle="tab" data-bs-toggle="tab" data-target="#tab-easytransac" data-bs-target="#tab-easytransac" class="nav-link" aria-selected="false" role="tab" tabindex="-1">' . $label . '</a></li>';
    }

    private function injectFallbackScript(string $output, string $tab_label, string $tab_content): string {
        $script = strtr(<<<'HTML'
<script>
(function() {
  const tabLabel = __TAB_LABEL__;
  const tabHtml = __TAB_HTML__;
  const initFlag = "__easytransacProductTabInit";

  function getTabPane() {
    return document.getElementById("tab-easytransac");
  }

  function getEasyTransacTrigger() {
    return document.querySelector('[data-target="#tab-easytransac"], [data-bs-target="#tab-easytransac"], [href="#tab-easytransac"]');
  }

  function getTabTargetSelector(trigger) {
    if (!trigger) {
      return "";
    }

    const explicitTarget = trigger.getAttribute("data-target") || trigger.getAttribute("data-bs-target");

    if (explicitTarget && explicitTarget.charAt(0) === "#") {
      return explicitTarget;
    }

    const href = trigger.getAttribute("href") || "";
    const hashIndex = href.indexOf("#");

    if (hashIndex !== -1) {
      return href.substring(hashIndex);
    }

    return "";
  }

  function activateProductTab(trigger) {
    const selector = getTabTargetSelector(trigger);
    const pane = selector ? document.querySelector(selector) : null;

    if (!trigger || !pane) {
      return;
    }

    const tabList = trigger.closest(".nav-tabs") || document.querySelector(".nav.nav-tabs");
    const tabContent = pane.parentElement;

    if (tabList) {
      tabList.querySelectorAll("li").forEach(function(item) {
        item.classList.remove("active");
      });

      tabList.querySelectorAll("a, button").forEach(function(item) {
        item.classList.remove("active");
        item.setAttribute("aria-selected", "false");
      });
    }

    if (tabContent) {
      tabContent.querySelectorAll(".tab-pane").forEach(function(item) {
        item.classList.remove("active", "show", "in");
        item.style.display = "";
      });
    }

    const item = trigger.closest("li");

    if (item) {
      item.classList.add("active");
    }

    trigger.classList.add("active");
    trigger.setAttribute("aria-selected", "true");
    pane.classList.add("active", "show", "in");
    pane.style.display = "";
  }

  function activateEasyTransacTab() {
    activateProductTab(getEasyTransacTrigger());
  }

  function deactivateEasyTransacTab() {
    const trigger = getEasyTransacTrigger();
    const pane = getTabPane();

    if (trigger) {
      trigger.classList.remove("active");
      trigger.setAttribute("aria-selected", "false");

      const item = trigger.closest("li");

      if (item) {
        item.classList.remove("active");
      }
    }

    if (pane) {
      pane.classList.remove("active", "show", "in");
    }
  }

  function getMinimumPrice() {
    const pane = getTabPane();
    const raw = pane ? pane.dataset.easytransacMinimumPrice : "100";
    const parsed = parseFloat(raw || "100");

    return Number.isFinite(parsed) ? parsed : 100;
  }

  function getMinimumPriceDisplay() {
    const pane = getTabPane();

    if (pane && pane.dataset.easytransacMinimumPriceDisplay) {
      return pane.dataset.easytransacMinimumPriceDisplay;
    }

    return "100 €";
  }

  function getPriceInput() {
    return document.querySelector("#input-price, input[name='price']");
  }

  function getSelectedModeInput() {
    return document.querySelector("input[name='easytransac_mode']:checked");
  }

  function getStandardModeInput() {
    return document.querySelector("input[name='easytransac_mode'][value='standard']");
  }

  function getMultiplePayPanel() {
    return document.getElementById("easytransac-multiplepay-settings");
  }

  function getMultiplePayModeInput() {
    return document.getElementById("input-easytransac-multiple-mode");
  }

  function getMultiplePayDaysRow() {
    return document.getElementById("easytransac-multiple-days-row");
  }

  function getMultiplePayMonthsRow() {
    return document.getElementById("easytransac-multiple-months-row");
  }

  function getPriceWarning() {
    return document.getElementById("easytransac-price-warning-inline");
  }

  function getPriceModalElement() {
    return document.getElementById("easytransac-price-modal");
  }

  function getCurrentPriceLabel() {
    return document.getElementById("easytransac-current-price");
  }

  function normalizePrice(rawValue) {
    let normalized = String(rawValue || "").trim();

    normalized = normalized.replace(/\s+/g, "").replace(",", ".").replace(/[^0-9.\-]/g, "");

    if (normalized.split(".").length > 2) {
      const parts = normalized.split(".");
      normalized = parts.shift() + "." + parts.join("");
    }

    const parsed = parseFloat(normalized);

    return Number.isFinite(parsed) ? parsed : 0;
  }

  function formatPrice(value) {
    if (!Number.isFinite(value)) {
      return "-";
    }

    return value.toLocaleString(undefined, {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    }) + " €";
  }

  function getCurrentPrice() {
    const priceInput = getPriceInput();

    return priceInput ? normalizePrice(priceInput.value) : 0;
  }

  function isRestrictedMode(mode) {
    return mode === "multiple" || mode === "rebill";
  }

  function updateCurrentPriceLabel() {
    const currentPriceLabel = getCurrentPriceLabel();

    if (currentPriceLabel) {
      currentPriceLabel.textContent = formatPrice(getCurrentPrice());
    }
  }

  function setMultiplePayState(enabled) {
    const multipleEnabledInput = document.getElementById("input-easytransac-multiple-enabled");

    if (multipleEnabledInput) {
      multipleEnabledInput.value = enabled ? "1" : "0";
    }
  }

  function switchToStandardMode() {
    const standardInput = getStandardModeInput();

    if (standardInput) {
      standardInput.checked = true;
    }
  }

  function togglePriceWarning(show) {
    const warning = getPriceWarning();

    if (warning) {
      warning.classList.toggle("d-none", !show);
    }
  }

  function toggleEasyTransacMultiplePay() {
    const mode = getSelectedModeInput();
    const panel = getMultiplePayPanel();

    if (!panel) {
      return;
    }

    panel.style.display = mode && mode.value === "multiple" ? "" : "none";
    setMultiplePayState(!!mode && mode.value === "multiple");
    toggleMultiplePayScheduleFields();
  }

  function toggleMultiplePayScheduleFields() {
    const modeInput = getMultiplePayModeInput();
    const daysRow = getMultiplePayDaysRow();
    const monthsRow = getMultiplePayMonthsRow();
    const schedule = modeInput ? modeInput.value : "daily";

    if (daysRow) {
      daysRow.style.display = schedule === "daily" ? "" : "none";
    }

    if (monthsRow) {
      monthsRow.style.display = schedule === "monthly" ? "" : "none";
    }
  }

  function showPriceModal() {
    updateCurrentPriceLabel();

    const modalElement = getPriceModalElement();

    if (modalElement && window.bootstrap && bootstrap.Modal) {
      bootstrap.Modal.getOrCreateInstance(modalElement).show();
      return;
    }

    if (modalElement && window.jQuery && jQuery.fn && jQuery.fn.modal) {
      jQuery(modalElement).modal("show");
      return;
    }

    let fallbackMessage = "Subscription and instalment modes are available only when the product price is greater than or equal to " + getMinimumPriceDisplay() + ".";

    if (modalElement) {
      const modalBody = modalElement.querySelector(".modal-body");

      if (modalBody) {
        fallbackMessage = modalBody.innerText.replace(/\n\s+/g, "\n").trim();
      }
    }

    window.alert(fallbackMessage);
  }

  function enforceMinimumPrice(showModal) {
    updateCurrentPriceLabel();

    const modeInput = getSelectedModeInput();

    if (!modeInput || !isRestrictedMode(modeInput.value)) {
      togglePriceWarning(false);
      toggleEasyTransacMultiplePay();
      return true;
    }

    if (getCurrentPrice() >= getMinimumPrice()) {
      togglePriceWarning(false);
      toggleEasyTransacMultiplePay();
      return true;
    }

    switchToStandardMode();
    setMultiplePayState(false);
    togglePriceWarning(true);
    toggleEasyTransacMultiplePay();

    if (showModal) {
      showPriceModal();
    }

    return false;
  }

  function ensureEasyTransacTab() {
    const tabList = document.querySelector(".nav.nav-tabs");
    const tabContent = document.querySelector(".tab-content");

    if (!tabList || !tabContent) {
      return;
    }

    const existingTrigger = tabList.querySelector('[href="#tab-easytransac"], [data-target="#tab-easytransac"], [data-bs-target="#tab-easytransac"]');
    const existingPane = getTabPane();

    if (!existingTrigger) {
      const sampleTrigger = tabList.querySelector("[data-bs-toggle='tab']");
      const item = document.createElement("li");
      item.className = "nav-item";
      item.setAttribute("role", "presentation");

      let trigger;

      if (sampleTrigger && sampleTrigger.tagName === "BUTTON") {
        trigger = document.createElement("button");
        trigger.type = "button";
        trigger.setAttribute("data-bs-toggle", "tab");
        trigger.setAttribute("data-toggle", "tab");
        trigger.setAttribute("data-bs-target", "#tab-easytransac");
        trigger.setAttribute("data-target", "#tab-easytransac");
      } else {
        trigger = document.createElement("a");
        trigger.href = "javascript:void(0);";
        trigger.setAttribute("data-bs-toggle", "tab");
        trigger.setAttribute("data-toggle", "tab");
        trigger.setAttribute("data-bs-target", "#tab-easytransac");
        trigger.setAttribute("data-target", "#tab-easytransac");
        trigger.setAttribute("tabindex", "-1");
      }

      trigger.className = "nav-link";
      trigger.setAttribute("aria-selected", "false");
      trigger.setAttribute("role", "tab");
      trigger.textContent = tabLabel;

      item.appendChild(trigger);
      tabList.appendChild(item);
    }

    if (!existingPane) {
      const wrapper = document.createElement("div");
      wrapper.innerHTML = tabHtml;

      const pane = wrapper.firstElementChild;

      if (pane) {
        tabContent.appendChild(pane);
      }
    }
  }

  function handlePriceMutation() {
    const modeInput = getSelectedModeInput();

    updateCurrentPriceLabel();

    if (modeInput && isRestrictedMode(modeInput.value)) {
      enforceMinimumPrice(false);
    } else {
      setMultiplePayState(false);
      togglePriceWarning(false);
      toggleEasyTransacMultiplePay();
    }
  }

  function initEasyTransacTab() {
    ensureEasyTransacTab();
    updateCurrentPriceLabel();
    enforceMinimumPrice(false);
  }

  document.addEventListener("change", function(event) {
    if (!event.target) {
      return;
    }

    if (event.target.name === "easytransac_mode") {
      if (isRestrictedMode(event.target.value)) {
        enforceMinimumPrice(true);
      } else {
        setMultiplePayState(false);
        togglePriceWarning(false);
        toggleEasyTransacMultiplePay();
      }
    }

    if (event.target.name === "easytransac_multiple_mode") {
      toggleMultiplePayScheduleFields();
    }

    if (event.target.id === "input-price" || event.target.name === "price") {
      handlePriceMutation();
    }
  });

  document.addEventListener("click", function(event) {
    const anyTabTrigger = event.target && event.target.closest
      ? event.target.closest(".nav-tabs a, .nav-tabs button")
      : null;
    const trigger = event.target && event.target.closest
      ? event.target.closest('[data-target="#tab-easytransac"], [data-bs-target="#tab-easytransac"], [href="#tab-easytransac"]')
      : null;

    if (!trigger) {
      if (anyTabTrigger) {
        const targetSelector = getTabTargetSelector(anyTabTrigger);

        if (targetSelector && document.querySelector(targetSelector)) {
          event.preventDefault();
          activateProductTab(anyTabTrigger);
        } else {
          deactivateEasyTransacTab();
        }
      }

      return;
    }

    event.preventDefault();
    activateEasyTransacTab();
  });

  document.addEventListener("input", function(event) {
    if (event.target && (event.target.id === "input-price" || event.target.name === "price")) {
      handlePriceMutation();
    }
  });

  if (window[initFlag]) {
    initEasyTransacTab();
    return;
  }

  window[initFlag] = true;

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", initEasyTransacTab);
  } else {
    initEasyTransacTab();
  }
})();
</script>
HTML, [
            '__TAB_LABEL__' => json_encode($tab_label),
            '__TAB_HTML__' => json_encode($tab_content),
        ]);

        if (stripos($output, '</body>') !== false) {
            return preg_replace('~</body>~i', $script . '</body>', $output, 1) ?? ($output . $script);
        }

        if (stripos($output, '</form>') !== false) {
            return preg_replace('~</form>~i', '</form>' . $script, $output, 1) ?? ($output . $script);
        }

        return $output . $script;
    }

    public function injectTab(&$route, &$data, &$output): void {
        if (!is_string($output) || $output === '') {
            return;
        }

        if (strpos($output, 'tab-easytransac') !== false) {
            return;
        }

        $this->load->language('extension/payment/easytransac_product');
        $this->load->model('extension/payment/easytransac_product');

        $product_id = isset($this->request->get['product_id']) ? (int)$this->request->get['product_id'] : 0;
        $easytransac_product = $product_id ? $this->model_extension_payment_easytransac_product->getProductSettings($product_id) : [];

        $view_data = [
            'tab_easytransac' => $this->language->get('tab_easytransac'),
            'entry_easytransac_mode' => $this->language->get('entry_easytransac_mode'),
            'entry_easytransac_multiple_enabled' => $this->language->get('entry_easytransac_multiple_enabled'),
            'entry_easytransac_multiple_mode' => $this->language->get('entry_easytransac_multiple_mode'),
            'entry_easytransac_multiple_days_value' => $this->language->get('entry_easytransac_multiple_days_value'),
            'entry_easytransac_multiple_months_value' => $this->language->get('entry_easytransac_multiple_months_value'),
            'help_easytransac_intro' => $this->language->get('help_easytransac_intro'),
            'help_easytransac_multiple_enabled' => $this->language->get('help_easytransac_multiple_enabled'),
            'help_easytransac_multiple_mode' => $this->language->get('help_easytransac_multiple_mode'),
            'help_easytransac_multiple_days_value' => $this->language->get('help_easytransac_multiple_days_value'),
            'help_easytransac_multiple_months_value' => $this->language->get('help_easytransac_multiple_months_value'),
            'text_easytransac_standard' => $this->language->get('text_easytransac_standard'),
            'text_easytransac_standard_help' => $this->language->get('text_easytransac_standard_help'),
            'text_easytransac_multiple' => $this->language->get('text_easytransac_multiple'),
            'text_easytransac_multiple_help' => $this->language->get('text_easytransac_multiple_help'),
            'text_easytransac_rebill' => $this->language->get('text_easytransac_rebill'),
            'text_easytransac_daily' => $this->language->get('text_easytransac_daily'),
            'text_easytransac_monthly' => $this->language->get('text_easytransac_monthly'),
            'text_easytransac_by_days' => $this->language->get('text_easytransac_by_days'),
            'text_easytransac_by_months' => $this->language->get('text_easytransac_by_months'),
            'text_easytransac_select' => $this->language->get('text_easytransac_select'),
            'text_easytransac_rebill_soon' => $this->language->get('text_easytransac_rebill_soon'),
            'text_easytransac_price_warning_inline' => $this->language->get('text_easytransac_price_warning_inline'),
            'text_easytransac_price_modal_title' => $this->language->get('text_easytransac_price_modal_title'),
            'text_easytransac_price_modal_body' => $this->language->get('text_easytransac_price_modal_body'),
            'text_easytransac_required_minimum_price' => $this->language->get('text_easytransac_required_minimum_price'),
            'text_easytransac_current_product_price' => $this->language->get('text_easytransac_current_product_price'),
            'text_easytransac_price_modal_help' => $this->language->get('text_easytransac_price_modal_help'),
            'text_easytransac_subscription_detected' => $this->language->get('text_easytransac_subscription_detected'),
            'button_easytransac_ok' => $this->language->get('button_easytransac_ok'),
            'button_easytransac_close' => $this->language->get('button_easytransac_close'),
            'easytransac_mode' => $easytransac_product['et_mode'] ?? 'standard',
            'easytransac_multiple_enabled' => (($easytransac_product['et_mode'] ?? 'standard') === 'multiple') ? 1 : (int)($easytransac_product['mp_enabled'] ?? 0),
            'easytransac_multiple_mode' => $easytransac_product['mp_mode'] ?? 'daily',
            'easytransac_multiple_days_value' => (($easytransac_product['mp_mode'] ?? 'daily') === 'daily') ? (int)($easytransac_product['mp_value'] ?? 2) : 2,
            'easytransac_multiple_months_value' => (($easytransac_product['mp_mode'] ?? 'daily') === 'monthly') ? (int)($easytransac_product['mp_value'] ?? 1) : 1,
            'easytransac_has_subscription' => strpos($output, 'tab-subscription') !== false,
            'easytransac_minimum_price' => 100,
            'easytransac_minimum_price_display' => '100 €',
        ];

        $tab_content = $this->load->view('extension/payment/easytransac_product_tab', $view_data);
        $tab_button = $this->buildTabTrigger($view_data['tab_easytransac'], strpos($output, 'data-bs-target="#tab-general"') !== false);

        if (preg_match('~(<ul\b[^>]*class="[^"]*\bnav-tabs\b[^"]*"[^>]*>)(.*?(?:#tab-general|data-bs-target="#tab-general").*?)(</ul>)~is', $output, $matches, PREG_OFFSET_CAPTURE)) {
            $full_match = $matches[0][0];
            $start = $matches[1][0];
            $middle = $matches[2][0];
            $end = $matches[3][0];
            $replacement = $start . $middle . $tab_button . $end;
            $output = substr_replace($output, $replacement, $matches[0][1], strlen($full_match));
        }

        if (preg_match('~(<div\b[^>]*class="[^"]*\btab-content\b[^"]*"[^>]*>)~i', $output)) {
            $output = preg_replace('~(<div\b[^>]*class="[^"]*\btab-content\b[^"]*"[^>]*>)~i', '$1' . $tab_content, $output, 1) ?? $output;
        } elseif (strpos($output, '</form>') !== false) {
            $output = preg_replace('~</form>~i', $tab_content . '</form>', $output, 1) ?? $output;
        }

        $output = $this->injectFallbackScript($output, $view_data['tab_easytransac'], $tab_content);
    }

    public function afterAddProduct(&$route, &$args, &$output): void {
        $product_id = (int)$output;

        if ($product_id <= 0 || !isset($args[1]) || !is_array($args[1])) {
            return;
        }

        $this->load->model('extension/payment/easytransac_product');
        $this->model_extension_payment_easytransac_product->saveProductSettings($product_id, $args[1]);
    }

    public function afterEditProduct(&$route, &$args, &$output): void {
        $product_id = isset($args[0]) ? (int)$args[0] : 0;
        $data = $args[1] ?? null;

        if ($product_id <= 0 || !is_array($data)) {
            return;
        }

        $this->load->model('extension/payment/easytransac_product');
        $this->model_extension_payment_easytransac_product->saveProductSettings($product_id, $data);
    }

    public function beforeDeleteProduct(&$route, &$args): void {
        $product_id = isset($args[0]) ? (int)$args[0] : 0;

        if ($product_id <= 0) {
            return;
        }

        $this->load->model('extension/payment/easytransac_product');
        $this->model_extension_payment_easytransac_product->deleteProductSettings($product_id);
    }
}
