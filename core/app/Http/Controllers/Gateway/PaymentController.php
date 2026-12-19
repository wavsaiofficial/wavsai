<?php

namespace App\Http\Controllers\Gateway;

use App\Constants\Status;
use App\Http\Controllers\Controller;
use App\Http\Controllers\User\PurchasePlanController;
use App\Lib\FormProcessor;
use App\Models\AdminNotification;
use App\Models\Deposit;
use App\Models\GatewayCurrency;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    public function deposit()
    {
        $gatewayCurrency = GatewayCurrency::whereHas('method', function ($gate) {
            $gate->where('status', Status::ENABLE);
        })->with('method')->orderby('name')->get();
        $pageTitle = 'Deposit Methods';
        return view('Template::user.payment.deposit', compact('gatewayCurrency', 'pageTitle'));
    }

    public function depositInsert(Request $request)
    {
        $request->validate([
            'amount'    => 'required|numeric|gt:0',
            'gateway'   => 'required',
            'currency'  => 'required',
        ]);

        $user = auth()->user();
        $gate = GatewayCurrency::whereHas('method', function ($gate) {
            $gate->where('status', Status::ENABLE);
        })->where('method_code', $request->gateway)->where('currency', $request->currency)->first();

        if (!$gate) {
            $notify[] = ['error', 'Invalid gateway'];
            return back()->withNotify($notify);
        }

        if (session()->has('pricing_plan')) {
            $coupon      = session()->get('coupon');
            $pricingPlan = session()->get('pricing_plan');
            $url         = urlPath('user.subscription.index', ['tab' => 'current-plan']);
            $planPrice   = getAmount(getPlanPurchasePrice($pricingPlan, $pricingPlan->recurring_type));

            if($coupon){
                $amount = applyCouponDiscount($coupon, $planPrice);
            }else {
                $amount  = $planPrice;
            }
        } else {
            $url    = urlPath('user.deposit.history');
            $amount = $request->amount;
        }

        // $amount is the server's figure: for a plan it is the plan price, whatever the browser
        // posted. The limits, the charge and the wallet credit must all use this same value.
        if ($gate->min_amount > $amount || $gate->max_amount < $amount) {
            $notify[] = ['error', 'Please follow deposit limit'];
            return back()->withNotify($notify);
        }

        $charge      = $gate->fixed_charge + ($amount * $gate->percent_charge / 100);
        $payable     = $amount + $charge;
        $finalAmount = $payable * $gate->rate;

        $data                      = new Deposit();
        $data->user_id             = $user->id;
        $data->plan_id             = $pricingPlan->id ?? 0;
        $data->coupon_id           = $coupon->id ?? 0;
        $data->plan_recurring_type = $pricingPlan->recurring_type ?? 0;
        $data->method_code         = $gate->method_code;
        $data->method_currency     = strtoupper($gate->currency);
        $data->amount              = $amount;
        $data->charge              = $charge;
        $data->rate                = $gate->rate;
        $data->final_amount        = $finalAmount;
        $data->btc_amount          = 0;
        $data->btc_wallet          = "";
        $data->trx                 = getTrx();
        $data->success_url         = $url;
        $data->failed_url          = $url;
        $data->save();

        session()->put('Track', $data->trx);
        session()->put('pricing_plan');
        session()->forget('coupon');

        return to_route('user.deposit.confirm');
    }

    public function appDepositConfirm($hash)
    {
        try {
            $id = decrypt($hash);
        } catch (\Exception $ex) {
            abort(404);
        }
        $data = Deposit::where('id', $id)->where('status', Status::PAYMENT_INITIATE)->orderBy('id', 'DESC')->firstOrFail();
        $user = User::findOrFail($data->user_id);
        auth()->login($user);
        session()->put('Track', $data->trx);
        return to_route('user.deposit.confirm');
    }

    public function depositConfirm()
    {
        $track = session()->get('Track');
        $deposit = Deposit::where('trx', $track)->where('status', Status::PAYMENT_INITIATE)->orderBy('id', 'DESC')->with('gateway')->firstOrFail();

        if ($deposit->method_code >= 1000) {
            return to_route('user.deposit.manual.confirm');
        }


        $dirName = $deposit->gateway->alias;
        $new = __NAMESPACE__ . '\\' . $dirName . '\\ProcessController';

        $data = $new::process($deposit);
        $data = json_decode($data);


        if (isset($data->error)) {
            $notify[] = ['error', $data->message];
            return back()->withNotify($notify);
        }
        if (isset($data->redirect)) {
            return redirect($data->redirect_url);
        }

        // for Stripe V3
        if (@$data->session) {
            $deposit->btc_wallet = $data->session->id;
            $deposit->save();
        }

        $pageTitle = 'Payment Confirm';
        return view("Template::$data->view", compact('data', 'pageTitle', 'deposit'));
    }

    /**
     * Credit a completed deposit to the user's balance.
     *
     * The credit runs inside a transaction with row level locks. The deposit is re-read
     * under lockForUpdate() because the caller loaded its copy before any lock was held,
     * so its status may already be stale by the time we get here. Without that re-read two
     * concurrent IPN callbacks for the same trx can both pass the status check and credit
     * the balance twice.
     */
    public static function userDataUpdate($deposit, $isManual = null)
    {
        $result = DB::transaction(function () use ($deposit, $isManual) {

            $lockedDeposit = Deposit::where('id', $deposit->id)->lockForUpdate()->first();

            if (!$lockedDeposit) {
                return null;
            }

            // A gateway callback may only complete a deposit that is still awaiting payment.
            // PAYMENT_PENDING belongs to manual deposits and is released by an admin, which is
            // the only caller that passes $isManual.
            $completable = $isManual
                ? [Status::PAYMENT_INITIATE, Status::PAYMENT_PENDING]
                : [Status::PAYMENT_INITIATE];

            if (!in_array($lockedDeposit->status, $completable)) {
                return null;
            }

            // A credited deposit always leaves exactly one transaction behind, so finding one
            // means a replayed or concurrent callback already did this work.
            $alreadyCredited = Transaction::where('trx', $lockedDeposit->trx)
                ->where('remark', 'deposit')
                ->exists();

            if ($alreadyCredited) {
                return null;
            }

            $lockedDeposit->status = Status::PAYMENT_SUCCESS;
            $lockedDeposit->save();

            $user = User::where('id', $lockedDeposit->user_id)->lockForUpdate()->first();
            $user->balance += $lockedDeposit->amount;
            $user->save();

            $methodName = $lockedDeposit->methodName();

            $transaction                = new Transaction();
            $transaction->user_id       = $lockedDeposit->user_id;
            $transaction->amount        = $lockedDeposit->amount;
            $transaction->post_balance  = $user->balance;
            $transaction->charge        = $lockedDeposit->charge;
            $transaction->trx_type      = '+';
            $transaction->details       = 'Deposit Via ' . $methodName;
            $transaction->trx           = $lockedDeposit->trx;
            $transaction->remark        = 'deposit';
            $transaction->save();

            if (!$isManual) {
                $adminNotification            = new AdminNotification();
                $adminNotification->user_id   = $user->id;
                $adminNotification->title     = 'Deposit successful via ' . $methodName;
                $adminNotification->click_url = urlPath('admin.deposit.successful');
                $adminNotification->save();
            }

            // The plan purchase debits the same balance row it was just credited on, so it has
            // to settle inside this transaction rather than after it.
            if ($lockedDeposit->plan_id) {
                $plan = @$lockedDeposit->pricingPlan;
                PurchasePlanController::updateUserSubscription($user, $plan, $lockedDeposit->plan_recurring_type, Status::GATEWAY_PAYMENT, $lockedDeposit->method_code, $lockedDeposit->coupon);
            }

            return [
                'user'       => $user,
                'deposit'    => $lockedDeposit,
                'methodName' => $methodName,
                'isPlan'     => (bool) $lockedDeposit->plan_id,
            ];
        });

        if (!$result) {
            return;
        }

        // Keep the caller's instance in step with what was committed.
        $deposit->status = Status::PAYMENT_SUCCESS;

        if ($result['isPlan']) {
            return;
        }

        $user          = $result['user'];
        $lockedDeposit = $result['deposit'];

        notify($user, $isManual ? 'DEPOSIT_APPROVE' : 'DEPOSIT_COMPLETE', [
            'method_name'     => $result['methodName'],
            'method_currency' => $lockedDeposit->method_currency,
            'method_amount'   => showAmount($lockedDeposit->final_amount, currencyFormat: false),
            'amount'          => showAmount($lockedDeposit->amount, currencyFormat: false),
            'charge'          => showAmount($lockedDeposit->charge, currencyFormat: false),
            'rate'            => showAmount($lockedDeposit->rate, currencyFormat: false),
            'trx'             => $lockedDeposit->trx,
            'post_balance'    => showAmount($user->balance)
        ]);
    }

    public function manualDepositConfirm()
    {
        $track = session()->get('Track');
        $data = Deposit::with('gateway')->where('status', Status::PAYMENT_INITIATE)->where('trx', $track)->first();
        abort_if(!$data, 404);
        if ($data->method_code > 999) {
            $pageTitle = 'Confirm Deposit';
            $method = $data->gatewayCurrency();
            $gateway = $method->method;
            return view('Template::user.payment.manual', compact('data', 'pageTitle', 'method', 'gateway'));
        }
        abort(404);
    }

    public function manualDepositUpdate(Request $request)
    {
        $track           = session()->get('Track');
        $data            = Deposit::with('gateway')->where('status', Status::PAYMENT_INITIATE)->where('trx', $track)->first();
        abort_if(!$data, 404);
        $gatewayCurrency = $data->gatewayCurrency();
        $gateway         = $gatewayCurrency->method;
        $formData        = $gateway->form->form_data;

        $formProcessor  = new FormProcessor();
        $validationRule = $formProcessor->valueValidation($formData);
        $request->validate($validationRule);
        $userData = $formProcessor->processFormData($request, $formData);


        $data->detail = $userData;
        $data->status = Status::PAYMENT_PENDING;
        $data->save();


        $adminNotification            = new AdminNotification();
        $adminNotification->user_id   = $data->user->id;
        $adminNotification->title     = 'Deposit request from ' . $data->user->username;
        $adminNotification->click_url = urlPath('admin.deposit.details', $data->id);
        $adminNotification->save();

        notify($data->user, 'DEPOSIT_REQUEST', [
            'method_name' => $data->gatewayCurrency()->name,
            'method_currency' => $data->method_currency,
            'method_amount' => showAmount($data->final_amount, currencyFormat: false),
            'amount' => showAmount($data->amount, currencyFormat: false),
            'charge' => showAmount($data->charge, currencyFormat: false),
            'rate' => showAmount($data->rate, currencyFormat: false),
            'trx' => $data->trx
        ]);

        $notify[] = ['success', 'You have deposit request has been taken'];
        return to_route('user.deposit.history')->withNotify($notify);
    }
}
