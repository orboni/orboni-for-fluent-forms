<?php

defined('ABSPATH') || exit;

use FluentForm\App\Helpers\Helper;
use FluentForm\App\Modules\Payments\PaymentMethods\BaseProcessor;
use FluentForm\App\Services\Form\SubmissionHandlerService;

/**
 * Fluent Forms' payment processor for crypto. Fluent Forms saves the entry
 * as Pending and hands it to {@see handlePaymentAction()}, which opens its
 * transaction as Stripe's hosted checkout does and answers the form's
 * script with Orboni's payment page, where its own `normalRedirect` sends
 * the payer. Its base class's steps (a payment status changed, the paid
 * total, the form's actions) are the ones {@see Orboni_FF_Entries} takes
 * once the payment is final, so every hook of Fluent Forms fires as for
 * its own gateways.
 */
class Orboni_FF_Processor extends BaseProcessor
{
    /** @var string */
    public $method = Orboni_FF_Settings::ID;

    public function init()
    {
        add_action('fluentform/process_payment_'.$this->method, [$this, 'handlePaymentAction'], 10, 6);
    }

    /** What it read of the entry and its form forgotten: the next step reads them again. */
    public function forget()
    {
        $this->submission = null;
        $this->form = null;
    }

    /** "test" or "live", by the key: Fluent Forms keeps it with the transaction. */
    public function getPaymentMode()
    {
        return Orboni_FF_Settings::is_test_key() ? 'test' : 'live';
    }

    /**
     * The form sent with Crypto chosen: Fluent Forms has saved the entry as
     * Pending, with its order lines. Its transaction is opened (or its
     * pending one taken up, when the form is sent again for the same entry),
     * and the payer sent to the payment page. A refusal is the form's error,
     * with a note on the entry; the form, sent again, takes the same entry up.
     *
     * @param  int  $submissionId
     * @param  array<string, mixed>  $submissionData
     * @param  object  $form
     * @param  array<string, mixed>  $methodSettings
     * @param  bool  $hasSubscriptions
     * @param  int  $totalPayable
     */
    public function handlePaymentAction($submissionId, $submissionData, $form, $methodSettings, $hasSubscriptions, $totalPayable = 0)
    {
        $entry_id = (int) $submissionId;
        Orboni_FF_Entries::payer_here();
        $this->setSubmissionId($entry_id);
        $this->form = $form;
        $submission = $this->getSubmission();
        if (! $submission) {
            return;
        }

        if ($hasSubscriptions) {
            // Refused before the entry was saved too ({@see Orboni_FF_Method::check_items()}); here when another plugin let it through.
            Orboni_FF_Entries::note($entry_id, __('The form has a plan that bills again, which crypto cannot pay: crypto is sent from the payer\'s wallet each time, and nothing is charged later by itself.', 'orboni-for-fluent-forms'));
            $this->refuse($entry_id, Orboni_FF_Checkout::refusal('subscription'));
        }

        // Nothing to pay: Fluent Forms goes on as for a free entry, as with its own gateways.
        if (! $this->getAmountTotal()) {
            return;
        }

        if (! Orboni_FF_Settings::is_ready()) {
            $this->refuse($entry_id, Orboni_FF_Checkout::refusal('unavailable'));
        }

        $transaction = $this->createInitialPendingTransaction($submission, false);
        if (! $transaction) {
            $this->refuse($entry_id, Orboni_FF_Checkout::refusal('unavailable'));
        }
        Orboni_FF_Entries::set_meta($entry_id, Orboni_FF_Entries::META_TRANSACTION, (string) (int) $transaction->id);
        Orboni_FF_Entries::token($entry_id);

        $page = Orboni_FF_Checkout::payment_page($entry_id);
        if (is_wp_error($page)) {
            if ($page->get_error_code() === 'paid') {
                // Taken up again after its payment arrived: the form's own confirmation.
                wp_send_json_success($this->confirmation($entry_id), 200);
            }
            $this->refuse($entry_id, $page->get_error_message());
        }

        wp_send_json_success([
            'nextAction' => 'payment',
            'actionName' => 'normalRedirect',
            'redirect_url' => $page,
            'message' => __('You are being sent to the payment page to pay with crypto. Please wait…', 'orboni-for-fluent-forms'),
            'result' => [
                'insert_id' => $entry_id,
            ],
        ], 200);
    }

    /**
     * The form's confirmation for a paid entry. Fluent Forms' own
     * `getReturnData()` runs the form's actions when they have not run: only
     * once they have (the webhook may be inside them right now) is it asked;
     * before, its service builds the confirmation alone, and the actions
     * stay with the step that runs them once.
     *
     * @return array<string, mixed>
     */
    public function confirmation($entry_id)
    {
        $this->setSubmissionId((int) $entry_id);
        $this->forget();
        if (Helper::getSubmissionMeta((int) $entry_id, 'is_form_action_fired') === 'yes') {
            return $this->getReturnData();
        }
        $entry = $this->getSubmission();

        return [
            'insert_id' => (int) $entry_id,
            'result' => (new SubmissionHandlerService)->getReturnData((int) $entry_id, $this->getForm(), is_array($entry->response) ? $entry->response : []),
            'error' => '',
        ];
    }

    /**
     * The form's error, as Fluent Forms shows a gateway's; the entry's
     * hidden key goes back with it, so the form sent again takes the same
     * entry up instead of saving another.
     */
    private function refuse($entry_id, $message)
    {
        $data = ['errors' => $message];
        $hash = Helper::getSubmissionMeta((int) $entry_id, '__entry_intermediate_hash');
        if (is_string($hash) && $hash !== '') {
            $data['append_data'] = ['__entry_intermediate_hash' => $hash];
        }

        wp_send_json($data, 423);
    }
}
