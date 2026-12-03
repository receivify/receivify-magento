<?php
/**
 * Receivify for Magento 2 — the "Test connection" button in the method's
 * settings.
 *
 * Posts (with the admin form key) to receivify/connection/test, which checks
 * the SAVED configuration — save first, then test — and prints the result
 * under the button. All text from the server is inserted with .text(), never
 * as HTML.
 *
 * @license MIT
 */
declare(strict_types=1);

namespace Receivify\Payments\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class TestConnection extends Field
{
    /** No "use default" checkbox and no scope label: it is a button. */
    public function render(AbstractElement $element)
    {
        $element->unsScope()->unsCanUseWebsiteValue()->unsCanUseDefaultValue();
        return parent::render($element);
    }

    protected function _getElementHtml(AbstractElement $element)
    {
        $id = $element->getHtmlId();

        $html = '<button type="button" class="action-default scalable" id="' . $this->escapeHtmlAttr($id) . '_button">'
            . '<span>' . $this->escapeHtml(__('Test connection')) . '</span></button>'
            . '<div id="' . $this->escapeHtmlAttr($id) . '_result" style="margin-top:10px" aria-live="polite"></div>';

        // JSON_HEX_* so nothing in the values can close the <script> element.
        $config = json_encode([
            'button' => '#' . $id . '_button',
            'result' => '#' . $id . '_result',
            'url' => $this->getUrl('receivify/connection/test'),
            'formKey' => $this->getFormKey(),
            'busy' => (string) __('Testing...'),
            'failed' => (string) __('The test request failed. Check that you are still logged in and try again.'),
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $html .= '<script>require(["jquery"], function ($) {'
            . 'var c = ' . $config . ';'
            . '$(c.button).on("click", function () {'
            . 'var box = $(c.result).empty().css("color", "").text(c.busy);'
            . '$.ajax({url: c.url, type: "POST", dataType: "json", data: {form_key: c.formKey}})'
            . '.done(function (r) {'
            . 'box.empty();'
            . 'var list = $("<ul>").css({margin: 0, paddingLeft: "18px"});'
            . '(r.lines || []).forEach(function (l) {'
            . '$("<li>").text(l.text).css("color", l.ok ? "#185b00" : "#b30000").appendTo(list);'
            . '});'
            . 'box.append(list);'
            . '})'
            . '.fail(function () { box.empty().text(c.failed).css("color", "#b30000"); });'
            . '});'
            . '});</script>';

        return $html;
    }
}
