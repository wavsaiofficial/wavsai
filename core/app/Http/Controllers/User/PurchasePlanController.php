<?php

namespace App\Http\Controllers\User;

use App\Constants\Status;
use App\Http\Controllers\Controller;
use App\Lib\SubscriptionManager;
use App\Models\Coupon;
use App\Models\PlanPurchase;
use App\Models\PricingPlan;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PurchasePlanController extends Controller
{
    public function checkCoupon(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'coupon' => 'required',
            'plan_id' => 'required',
        ], [
            'plan_id.required' => 'Please select a plan',
            'coupon.required' => 'Please enter a coupon code',
        ]);

        if ($validator->fails()) {
            return apiResponse("validation_error", "error", $validator->errors()->all(), [
                'success' => false,
            ]);
        }

        $user = auth()->user();
        $plan = PricingPlan::active()->find($request->plan_id);

        if (!$plan) {
            return apiResponse("not_found", "error", ["The selected plan is not found"], [
                'success' => false,
            ]);
        }

        $coupon = Coupon::active()->where('code', $request->coupon)->first();

        if (!$coupon) {
            return apiResponse("coupon_check", "error", ["The coupon code is invalid or does not exist"], [
                'success' => false,
            ]);
        }

        $purchasePrice = getPlanPurchasePrice($plan, $request->recurring_type);
        $refusal       = $coupon->refusalReason($user, $purchasePrice);

        if ($refusal) {
            return apiResponse("coupon_check", "error", [$refusal], [
                'success' => false,
            ]);
        }

        $discountAmount = $purchasePrice - applyCouponDiscount($coupon, $purchasePrice);

        return apiResponse("coupon_check", "success", ["Coupon applied successfully"], [
            'success'       => true,
            'coupon'        => $coupon,
            'discount'      => $discountAmount,
            'after_discount' => $purchasePrice - $discountAmount
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'pricing_plan_id'         => 'required',
            'plan_recurring'          => ['required', Rule::in([Status::MONTHLY, Status::YEARLY])],
            'purchase_payment_option' => ['required', Rule::in([Status::GATEWAY_PAYMENT, Status::WALLET_PAYMENT])],
        ]);

        $user        = auth()->user();
        $pricingPlan = PricingPlan::active()->find($request->pricing_plan_id);
        $coupon = null;

        if (!$pricingPlan) {
            $notify[] = ['error', 'The pricing plan is not found'];
            return back()->withNotify($notify);
        }

        if ($request->coupon_code) {
            $coupon = Coupon::active()->where('code', $request->coupon_code)->first();
        }

        $purchasePrice  = getPlanPurchasePrice($pricingPlan, $request->plan_recurring);

        if ($request->coupon_code) {
            $refusal = $coupon ? $coupon->refusalReason($user, $purchasePrice) : 'The coupon code is invalid or does not exist';

            if ($refusal) {
                $notify[] = ['error', $refusal];
                return back()->withNotify($notify);
            }

            $purchasePrice = applyCouponDiscount($coupon, $purchasePrice);
        }

        if ($purchasePrice <= 0) {
            // A coupon has its own usage limits, the once-only rule is for plans that are free.
            if (!$coupon && PlanPurchase::where('user_id', $user->id)->where('amount', "<=", $purchasePrice)->count()) {
                $notify[] = ['error', 'You cannot subscribe to the free plan more than once.'];
                return back()->withNotify($notify);
            }

            $this->updateUserSubscription($user, $pricingPlan, $request->plan_recurring, coupon: $coupon);

            $notify[] = ['success', 'Plan purchased successfully.'];
            return to_route('user.subscription.index', ['tab' => 'current-plan'])->withNotify($notify);
        }

        if ($request->purchase_payment_option == Status::GATEWAY_PAYMENT) {
            $pricingPlan->recurring_type = $request->plan_recurring;
            session()->put('pricing_plan', $pricingPlan);
            // Also clears the coupon of an earlier attempt that was not completed.
            session()->put('coupon', $coupon);
            return to_route('user.deposit.index');
        }

        // Check and debit under a lock, otherwise two clicks at once could spend the same balance twice.
        $purchased = DB::transaction(function () use ($user, $purchasePrice, $pricingPlan, $request, $coupon) {
            $lockedUser = User::where('id', $user->id)->lockForUpdate()->first();

            if ($lockedUser->balance < $purchasePrice) return false;

            self::updateUserSubscription($lockedUser, $pricingPlan, $request->plan_recurring, coupon: $coupon);
            return true;
        });

        if (!$purchased) {
            $notify[] = ['error', 'Insufficient balance.'];
            return back()->withNotify($notify);
        }

        $notify[] = ['success', 'Plan purchased successfully.'];
        return to_route('user.subscription.index', ['tab' => 'current-plan'])->withNotify($notify);
    }

    public static function updateUserSubscription($user, $pricingPlan, $recurringType, $method = Status::WALLET_PAYMENT, $methodCode = 0, $coupon = null)
    {
        $purchasePrice = getPlanPurchasePrice($pricingPlan, $recurringType);
        if ($coupon) {
            $purchasePrice  = applyCouponDiscount($coupon, $purchasePrice);
        }

        $discountAmount = getPlanPurchasePrice($pricingPlan, $recurringType) - $purchasePrice;

        $expireAt = SubscriptionManager::nextExpiry($user, $recurringType);

        SubscriptionManager::recordPurchase(
            user: $user,
            pricingPlan: $pricingPlan,
            recurringType: $recurringType,
            expireAt: $expireAt,
            amount: $purchasePrice,
            paymentMethod: $method,
            methodCode: $methodCode,
            coupon: $coupon,
            discountAmount: $discountAmount
        );

        $amount = getAmount($purchasePrice);

        $user->balance -= $amount;
        SubscriptionManager::applyPlan($user, $pricingPlan, $expireAt);
        $user->save();

        // Transaction
        if ($amount > 0) {
            $transaction               = new Transaction();
            $transaction->trx          = getTrx();
            $transaction->user_id      = $user->id;
            $transaction->amount       = $amount;
            $transaction->post_balance = $user->balance;
            $transaction->charge       = 0;
            $transaction->trx_type     = '-';
            $transaction->details      = 'Purchase plan: ' . $pricingPlan->name;
            $transaction->remark       = 'plan_purchase';
            $transaction->save();

            notify($user, "SUBSCRIPTION_PAYMENT", [
                'trx'          => $transaction->trx,
                'plan_name'    => $pricingPlan->name,
                'duration'     => showDateTime($expireAt),
                'amount'       => showAmount($transaction->amount, currencyFormat: false),
                'next_billing' => showDateTime($expireAt, 'd M Y'),
                'post_balance' => showAmount($user->balance, currencyFormat: false),
                'remark'       => $transaction->remark
            ]);

            $userTotalPurchaseCount = PlanPurchase::where('user_id', $user->id)->count();
            if ($user->ref_by && $userTotalPurchaseCount <= 1) {
                userReferralCommission($user, $purchasePrice);
            }
        }
    }
}
