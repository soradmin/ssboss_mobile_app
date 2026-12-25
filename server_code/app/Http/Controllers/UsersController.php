<?php

namespace App\Http\Controllers;

use App\Models\Cancellation;
use App\Models\Cart;
use App\Models\CompareList;
use App\Models\GuestUser;
use App\Models\Helper\ControllerHelper;
use App\Models\Helper\FileHelper;
use App\Models\Helper\MailHelper;
use App\Models\Helper\Response;
use App\Models\Helper\Utils;
use App\Models\Order;
use App\Models\OrderedProduct;
use App\Models\RatingReview;
use App\Models\ReviewImage;
use App\Models\Setting;
use App\Models\User;
use App\Models\Helper\Validation;
use App\Models\UserAddress;
use App\Models\UserWishlist;
use App\Models\Voucher;
use App\Services\OsonSmsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Laravel\Socialite\Facades\Socialite;

class UsersController extends ControllerHelper
{
    public function redirectToProvider(Request $request, $service)
    {
        try {

            return Socialite::driver($service)
                ->with(['state' => $request->user_token])
                ->redirect();

        } catch (\Exception $ex) {
            return response()->json(Validation::error(null, $ex->getMessage()));
        }
    }

    public function handleProviderCallback(Request $request, $service)
    {
        try {
            $userToken = $request->state; // <-- retrieved token
            $user = Socialite::driver($service)->stateless()->user();
            $socialVariable = $service . '_id';

            $existingUser = User::where($socialVariable, $user->id)
                ->orWhere('email', $user->email)
                ->first();

            if ($existingUser) {

                Auth::login($existingUser);

            } else {

                $newUser = [
                    'name' => $user->name,
                    'email' => $user->email,
                    $socialVariable => $user->id,
                    'password' => encrypt(rand(1000, 9999)),
                    'verified' => 1
                ];
                $newUser = User::create($newUser);
                Auth::login($newUser);
            }

            $authUser = Auth::user();
            $token = $authUser->createToken('user', ['user'])->accessToken;
            $id = $authUser->id;
            $name = $authUser->name;
            $email = $authUser->email;

            if ($userToken) {
                GuestUser::where('user_token', $userToken)->update([
                    'name' => $name,
                    'email' => $email
                ]);

                Cart::where('user_id', null)
                    ->where('user_token', $userToken)
                    ->update([
                        'user_id' => $id
                    ]);

                Order::where('user_id', null)
                    ->where('user_token', $userToken)
                    ->update([
                        'user_id' => $id
                    ]);

                UserAddress::where('user_id', null)
                    ->where('user_token', $userToken)
                    ->update([
                        'user_id' => $id
                    ]);

                Cancellation::where('user_id', null)
                    ->where('user_token', $userToken)
                    ->update([
                        'user_id' => $id
                    ]);
            }

            return redirect(env('FRONTEND_SOCIAL_REDIRECT', Utils::frontendSocialRedirect()) . '?token=' . $token . '&&user=' . $id . '&&email=' . $email . '&&name=' . $name);
        } catch (\Exception $ex) {
            return redirect(env('FRONTEND_SOCIAL_REDIRECT', Utils::frontendSocialRedirect()) . '?error=' . explode('response', $ex->getMessage())[0]);
        }
    }


    public function all(Request $request)
    {
        try {

            if ($can = Utils::userCan($this->user, 'user.view')) {
                return $can;
            }

            if ($request->q) {
                $q = $request->q;
                $data = User::query()
                    ->orderBy($request->orderby ?? 'created_at', $request->type ?? 'desc')
                    ->where(function ($query) use ($q) {
                        $query->where('email', 'LIKE', "%{$q}%")
                            ->orWhere('name', 'LIKE', "%{$q}%")
                            ->orWhere('phone', 'LIKE', "%{$q}%");
                    })
                    ->paginate(Config::get('constants.api.PAGINATION'));
            } else {
                $data = User::orderBy($request->orderby ?? 'created_at', $request->type ?? 'desc')
                    ->paginate(Config::get('constants.api.PAGINATION'));
            }

            $ids = [];
            foreach ($data as $item) {
                array_push($ids, $item->id);
                if ($request->time_zone) {
                    $item['created'] = Utils::formatDate(Utils::convertTimeToUSERzone($item->created_at, $request->time_zone));
                } else {
                    $item['created'] = Utils::formatDate($item->created_at);
                }
                $item['email'] = User::publicEmail($item->email);
                if ($item->phone) {
                    $item['phone'] = OsonSmsService::formatForDisplay($item->phone);
                }
            }


            User::whereIn('id', $ids)->where('viewed', false)->update([
                'viewed' => true
            ]);

            return response()->json(new Response($request->token, $data));
        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }




    public function deleteUser(Request $request)
    {
        try {

            $id = Auth::user()->id;

            $lang = $request->header('language');

            $user = User::find($id);

            if (is_null($user)) {
                return response()->json(Validation::noDataLang($lang));
            }

            Cart::where('user_id', $id)->delete();

            UserWishlist::where('user_id', $id)->delete();

            CompareList::where('user_id', $id)->delete();

            // Ordered products delete
            $orderedProducts = OrderedProduct::leftJoin('orders', 'ordered_products.order_id', '=', 'orders.id')
                ->where('orders.user_id', $id);

            $orderedProducts->delete();

            // Cancellation message  delete
            $cancellation = Cancellation::leftJoin('orders', 'cancellations.order_id', '=', 'orders.id')
                ->where('orders.user_id', $id);

            $cancellation->delete();

            Order::where('user_id', $id)->delete();

            // Review delete
            $reviewImages = ReviewImage::leftJoin('rating_reviews', 'review_images.rating_review_id', '=', 'rating_reviews.id')
                ->where('rating_reviews.user_id', $id);

            $rimages = $reviewImages->get();
            foreach ($rimages as $img) {
                FileHelper::deleteFile($img->image);
            }

            $reviewImages->delete();

            RatingReview::where('user_id', $id)->delete();


            // Address delete
            UserAddress::where('user_id', $id)->delete();

            if ($user->delete()) {
                return response()->json(new Response(
                    $request->token, $user, 200, __('lang.acc_deleted')
                ));
            }

            return response()->json(Validation::error($request->token, null, 'form', $lang));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }






    public function delete(Request $request, $id)
    {
        try {

            $lang = $request->header('language');
            if ($can = Utils::userCan($this->user, 'user.delete')) {
                return $can;
            }


            $ids = explode(",", $id);

            foreach ($ids as $i) {
                $user = User::find($i);

                if (is_null($user)) {
                    return response()->json(Validation::noDataLang($lang));
                }

                Cart::where('user_id', $i)->delete();

                UserWishlist::where('user_id', $i)->delete();

                CompareList::where('user_id', $i)->delete();

                // Ordered products delete
                $orderedProducts = OrderedProduct::leftJoin('orders', 'ordered_products.order_id', '=', 'orders.id')
                    ->where('orders.user_id', $i);

                $orderedProducts->delete();

                // Cancellation message  delete
                $cancellation = Cancellation::leftJoin('orders', 'cancellations.order_id', '=', 'orders.id')
                    ->where('orders.user_id', $i);

                $cancellation->delete();

                Order::where('user_id', $i)->delete();

                // Review delete
                $reviewImages = ReviewImage::leftJoin('rating_reviews', 'review_images.rating_review_id', '=', 'rating_reviews.id')
                    ->where('rating_reviews.user_id', $i);

                $rimages = $reviewImages->get();
                foreach ($rimages as $img) {
                    FileHelper::deleteFile($img->image);
                }

                $reviewImages->delete();

                RatingReview::where('user_id', $i)->delete();


                // Address delete
                UserAddress::where('user_id', $i)->delete();

                $user->delete();

            }


            return response()->json(new Response($request->token, true));

           // return response()->json(Validation::error($request->token, null, 'form', $lang));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function login(Request $request)
    {
        try {
            $lang = $request->header('language');

            $validator = Validation::phone_login($request, $lang);
            if ($validator)
                return response()->json($validator);

            if ($request->input('token')) {
                $this->auth->setToken($request->input('token'));

                $user = $this->auth->authenticate();
                if ($user) {
                    return response()->json(new Response($request->input('token'), $request->user()));
                }
            }

            $phone = OsonSmsService::normalizePhone($request->input('phone'));
            if ($phone) {
                $user = User::where('phone', $phone)->first();
            } else {
                $user = User::where('email', request('email'))->first();
            }

            $password_check = Validation::password_check($user, request('password'));
            if ($password_check) {
                return response()->json($password_check);
            }

            Auth::login($user);

            if (!$user->verified) {
                return response()->json(Validation::error(null,
                    __('lang.not_verified', [], $lang)
                ));
            }

            return response()->json(new Response(
                $request->token,
                $this->issueUserAuthPayload($user, $request)
            ));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }

    }

    public function updatePassword(Request $request)
    {
        try {
            $lang = $request->header('language');


            $validator = Validation::update_password($request);
            if ($validator) {
                return response()->json($validator);
            }

            $existingUser = User::where('email', $request->email)
                ->first();

            if (!$existingUser) {
                return response()->json(Validation::error(null,
                    __('lang.no_email', [], $lang)
                ));
            }


            if ($existingUser->code != $request->code) {
                return response()->json(Validation::error(null,
                    __('lang.code_invalid', [], $lang)
                ));
            }

            User::where('email', $request->email)->update([
                'password' => Hash::make($request->password)
            ]);

            return response()->json(new Response($request->token, $request->email));
        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }

    public function forgotPassword(Request $request)
    {
        try {
            $lang = $request->header('language');


            $validator = Validation::email_verification($request);
            if ($validator) {
                return response()->json($validator);
            }

            $existingUser = User::where('email', request('email'))
                ->first();

            if ($existingUser) {

                if (!$existingUser->verified) {
                    return response()->json(Validation::error(null,
                        __('lang.not_verified', [], $lang)
                    ));
                }

                try {
                    $code = MailHelper::codeSender($request, 'forgot_password', null, $lang);

                    User::where('email', $existingUser->email)->update(array('code' => $code));

                    return response()->json(new Response(null, $existingUser->email));

                } catch (\Exception $ex) {
                    return response()->json(Validation::error(null, explode('.', $ex->getMessage())[0]));
                }


            } else {
                return response()->json(Validation::error(null,
                    __('lang.not_exists', [], $lang)
                ));
            }
        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function verify(Request $request)
    {
        try {
            $lang = $request->header('language');

            // Новый поток: phone + code
            if ($request->filled('phone')) {
                return $this->verifyOtp($request);
            }

            $validator = Validation::user_verification($request);
            if ($validator) {
                return response()->json($validator);
            }

            $existingUser = User::where('email', request('email'))
                ->first();

            if ($existingUser) {
                if ($existingUser->code == request('code')) {

                    User::where('email', $existingUser->email)->update(array('verified' => true));

                    return response()->json(new Response($request->token, $existingUser));

                } else {
                    return response()->json(Validation::error(null,
                        __('lang.code_invalid', [], $lang)
                    ));
                }

            } else {
                return response()->json(Validation::error(null,
                    __('lang.not_exists', [], $lang)
                ));
            }
        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function signup(Request $request)
    {
        try {
            $lang = $request->header('language');

            // Новый поток: регистрация по телефону → отправка OTP
            if ($request->filled('phone')) {
                $validator = Validation::user_signup($request);
                if ($validator) {
                    return response()->json($validator);
                }

                // Сохраняем имя во временном поле через request для sendOtp
                return $this->sendOtp($request);
            }

            $validator = Validation::user_signup($request);
            if ($validator) {
                return response()->json($validator);
            }

            $existingUser = User::where('email', request('email'))
                ->first();

            if ($existingUser && $existingUser->verified) {
                return response()->json(Validation::error(null,
                    __('lang.email_verified', [], $lang)
                ));
            }

            $request['password'] = Hash::make(request('password'));


            $request['code'] = MailHelper::codeSender($request, null,
                __('lang.account_registration', [], $lang),
                $lang
            );

            if (!$existingUser) {
                User::create($request->all());
            } else {
                User::where('email', $existingUser->email)->update([
                    'code' => $request['code'],
                    'password' => $request['password'],
                    'name' => $request['name']
                ]);
            }

            return response()->json(new Response(null, $request->email));

        } catch (\Exception $ex) {
            return response()->json(Validation::error(null, explode('.', $ex->getMessage())[0]));
        }
    }

    /**
     * Отправка OTP на телефон (логин и регистрация).
     * POST /user/otp/send  { phone, name? }
     */
    public function sendOtp(Request $request)
    {
        try {
            $lang = $request->header('language');

            $validator = Validation::phone_otp_send($request);
            if ($validator) {
                return response()->json($validator);
            }

            $phone = OsonSmsService::normalizePhone($request->input('phone'));
            if (!$phone) {
                return response()->json(Validation::error(null,
                    $lang === 'tg'
                        ? 'Рақами телефон нодуруст аст. Формат: 992XXXXXXXXX'
                        : 'Некорректный номер телефона. Формат: 992XXXXXXXXX'
                ));
            }

            $user = User::where('phone', $phone)->first();
            $isNew = !$user;

            // Для регистрации нового пользователя имя желательно
            if ($isNew && $request->boolean('require_name', false) && !$request->filled('name')) {
                return response()->json(Validation::error(null,
                    $lang === 'tg' ? 'Номро ворид кунед' : 'Введите имя'
                ));
            }

            $resendSec = (int) config('osonsms.otp_resend_seconds', 60);
            if ($user && $user->otp_sent_at) {
                // Считаем от момента отправки к «сейчас», иначе Carbon 3 даёт отрицательный интервал.
                $elapsed = (int) Carbon::parse($user->otp_sent_at)->diffInSeconds(Carbon::now());
                if ($elapsed < 0) {
                    $elapsed = abs($elapsed);
                }
                if ($elapsed < $resendSec) {
                    $wait = max(1, $resendSec - $elapsed);
                    return response()->json(Validation::error(null,
                        ($lang === 'tg'
                            ? "Кодро пас аз {$wait} сония дубора фиристед"
                            : "Повторная отправка через {$wait} сек.")
                    ));
                }
            }

            $length = (int) config('osonsms.otp_length', 4);
            $min = (int) str_pad('1', $length, '0');
            $max = (int) str_pad('', $length, '9');
            $code = (string) random_int(max(1000, $min), max(9999, $max));
            if ($length === 4) {
                $code = (string) random_int(1000, 9999);
            }

            $sms = (new OsonSmsService())->sendOtp($phone, $code);
            if (!$sms['ok']) {
                return response()->json(Validation::error(null,
                    $lang === 'tg'
                        ? ('Ирсоли SMS нокомёб шуд: ' . ($sms['error'] ?? ''))
                        : ('Не удалось отправить SMS: ' . ($sms['error'] ?? 'ошибка провайдера'))
                ));
            }

            $name = trim((string) $request->input('name', ''));
            if (!$user) {
                // Черновик до верификации. Email заполняется позже в профиле.
                $placeholderEmail = $phone . '@phone.ssboss.local';
                $user = User::create([
                    'name' => $name !== '' ? $name : 'User',
                    'email' => $placeholderEmail,
                    'phone' => $phone,
                    'password' => Hash::make(Str::random(40)),
                    'code' => (int) $code,
                    'otp_sent_at' => Carbon::now(),
                    'verified' => false,
                ]);
            } else {
                $update = [
                    'code' => (int) $code,
                    'otp_sent_at' => Carbon::now(),
                ];
                if ($name !== '' && (!$user->name || $user->name === 'User')) {
                    $update['name'] = $name;
                }
                User::where('id', $user->id)->update($update);
            }

            return response()->json(new Response(null, [
                'phone' => $phone,
                'phone_display' => OsonSmsService::formatForDisplay($phone),
                'is_new' => $isNew,
                'resend_in' => $resendSec,
                'ttl' => (int) config('osonsms.otp_ttl_seconds', 300),
            ]));
        } catch (\Exception $ex) {
            return response()->json(Validation::error(null, explode('.', $ex->getMessage())[0]));
        }
    }

    /**
     * Проверка OTP: регистрация/вход по коду из SMS. Пароль не используется.
     * POST /user/otp/verify  { phone, code, name?, user_token? }
     */
    public function verifyOtp(Request $request)
    {
        try {
            $lang = $request->header('language');

            $validator = Validation::phone_otp_verify($request);
            if ($validator) {
                return response()->json($validator);
            }

            $phone = OsonSmsService::normalizePhone($request->input('phone'));
            if (!$phone) {
                return response()->json(Validation::error(null,
                    $lang === 'tg'
                        ? 'Рақами телефон нодуруст аст'
                        : 'Некорректный номер телефона'
                ));
            }

            $user = User::where('phone', $phone)->first();
            if (!$user) {
                return response()->json(Validation::error(null,
                    __('lang.not_exists', [], $lang)
                ));
            }

            $ttl = (int) config('osonsms.otp_ttl_seconds', 300);
            if ($user->otp_sent_at && Carbon::parse($user->otp_sent_at)->addSeconds($ttl)->isPast()) {
                return response()->json(Validation::error(null,
                    $lang === 'tg'
                        ? 'Муддати рамз ба охир расид. Рамзи нав дархост кунед'
                        : 'Срок действия кода истёк. Запросите новый код'
                ));
            }

            if ((string) $user->code !== (string) $request->input('code')) {
                return response()->json(Validation::error(null,
                    __('lang.code_invalid', [], $lang)
                ));
            }

            $isFirstVerification = !$user->verified;

            $name = trim((string) $request->input('name', ''));
            $updates = [
                'verified' => true,
                'code' => null,
            ];
            if ($name !== '') {
                $updates['name'] = $name;
            }

            User::where('id', $user->id)->update($updates);
            $user = User::find($user->id);

            Auth::login($user);
            $payload = $this->issueUserAuthPayload($user, $request);
            $payload['is_new'] = (bool) $isFirstVerification;
            $payload['password_sent'] = false;

            return response()->json(new Response($payload['token'] ?? '', $payload));
        } catch (\Exception $ex) {
            return response()->json(Validation::error(null, explode('.', $ex->getMessage())[0]));
        }
    }

    /**
     * Создание токена Passport + привязка guest-корзины.
     */
    private function issueUserAuthPayload(User $user, Request $request): array
    {
        $data = [];
        $data['expires_in'] = Carbon::now()->addMonths(12);
        Passport::personalAccessTokensExpireIn($data['expires_in']);
        $data['token'] = $user->createToken('user', ['user'])->accessToken;

        $userArr = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => User::publicEmail($user->email),
            'phone' => $user->phone,
        ];

        if ($request->user_token) {
            GuestUser::where('user_token', $request->user_token)->update([
                'name' => $user->name,
                'email' => $user->email,
            ]);

            Cart::where('user_id', null)
                ->where('user_token', $request->user_token)
                ->update(['user_id' => $user->id]);

            Order::where('user_id', null)
                ->where('user_token', $request->user_token)
                ->update(['user_id' => $user->id]);

            UserAddress::where('user_id', null)
                ->where('user_token', $request->user_token)
                ->update(['user_id' => $user->id]);

            Cancellation::where('user_id', null)
                ->where('user_token', $request->user_token)
                ->update(['user_id' => $user->id]);
        }

        $userArr['cart_count'] = Cart::where('user_id', $user->id)->sum('quantity');
        $data['user'] = $userArr;

        return $data;
    }

    public function logout(Request $request)
    {
        try {
            $lang = $request->header('language');


            Auth::user()->tokens->each(function ($token, $key) {
                if ($token->name === "user") $token->delete();
            });
            return Validation::success($request,
                __('lang.logged_out', [], $lang)
            );
        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function updateProfile(Request $request)
    {
        try {
            $lang = $request->header('language');


            $validator = Validation::userProfile($request);
            if ($validator) {
                return response()->json($validator);
            }

            $user = Auth::user();
            $updates = [
                'name' => $request->name
            ];

            $email = trim((string) $request->input('email', ''));
            if ($email !== '') {
                $taken = User::where('email', $email)
                    ->where('id', '!=', $user->id)
                    ->exists();
                if ($taken) {
                    return response()->json(Validation::error($request->token,
                        $lang === 'tg'
                            ? 'Ин почта аллакай истифода мешавад'
                            : 'Этот email уже занят'
                    ));
                }
                $updates['email'] = $email;
            }

            User::where('id', $user->id)->update($updates);

            return Validation::success($request, __('lang.profile_updated', [], $lang), [
                'name' => $updates['name'],
                'email' => $email !== '' ? $email : User::publicEmail($user->email),
            ]);

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function updateUserPassword(Request $request)
    {
        try {
            $lang = $request->header('language');

            $validator = Validation::updateUserPassword($request);
            if ($validator) {
                return response()->json($validator);
            }

            $user = User::where('id', Auth::user()->id)->first();

            $password_check = Validation::password_check($user, $request->current_password,
                __('lang.wrong_password', [], $lang)
            );
            if ($password_check) {
                return response()->json($password_check);
            }

            User::where('id', Auth::user()->id)->update([
                'password' => Hash::make($request->new_password)
            ]);

            return Validation::success($request,
                __('lang.password_updated', [], $lang)
            );
        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function profile(Request $request)
    {
        try {
            $lang = $request->header('language');

            if ($request->user('user')) {
                $user = $request->user('user');
                $user['cart_count'] = Cart::where('user_id', $user->id)->sum('quantity');
                $user['is_logged_in'] = true;
                unset($user['code']);
                $user['email'] = User::publicEmail($user->email);
                $user['phone'] = $user->phone;

            } else if ($request->user_token) {

                $setting = Setting::select('guest_checkout')->first();
                if(!$setting->guest_checkout){
                    return response()->json(Validation::unauthorized());
                }

                $user = GuestUser::where('user_token', $request->user_token)->first();
                $user['cart_count'] = Cart::where('user_token', $request->user_token)->sum('quantity');
                $user['is_logged_in'] = false;

            } else {
                return response()->json(Validation::nothingFoundLang($lang, 201));
            }

            return response()->json(new Response($request->token, $user));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function addressAction(Request $request)
    {
        try {
            $lang = $request->header('language');

            $validate = Validation::user_address($request);
            if ($validate) {
                return response()->json($validate);
            }

            $userAddress = null;


            if ($request->user_token && !$request->user('user')) {

                $guestUser = GuestUser::where('user_token', $request->user_token)
                    ->first();

                if (!$guestUser) {

                    GuestUser::create([
                        'user_token' => $request->user_token,
                        'name' => $request->name,
                        'email' => $request->email
                    ]);

                } else {

                    GuestUser::where('id', $guestUser->id)
                        ->update([
                            'name' => $request->name,
                            'email' => $request->email
                        ]);
                }
            }

            if($request->user('user')){
                $request['user_token'] = null;
            }

            if ($request->id) {

                $query = UserAddress::query();

                if ($request->user('user')) {

                                    if($request->user_id && $request->user_id != -1){
                                           $query = $query->where('user_id', $request->user_id);
                                       } else {

                                           if(Auth::user() && count(Auth::user()->roles) > 0 && Auth::user()->roles[0]->guard_name == 'admin'){

                                           } else {
                                               $query = $query->where('user_id', $request->user('user')->id);
                                           }

                                       }

                } else if ($request->user_token) {

                    $query = $query->where('user_token', $request->user_token);

                } else {
                    return response()->json(Validation::errorLang($lang));
                }

                $userAddress = $query->first();
            }

            $message = '';

            if (is_null($userAddress)) {

                if ($request->user('user')) {

                    if(!$request->user_id || $request->user_id == -1){




                                          if(Auth::user() && count(Auth::user()->roles) > 0 && Auth::user()->roles[0]->guard_name == 'admin'){


                                              $userByEmail = User::where('email', $request->email)->first();
                                              if($userByEmail) {
                                                  $request['user_id'] = $userByEmail->id;
                                              } else {

                                                  $user = User::create([
                                                      'email' => $request->email,
                                                      'password' => '',
                                                      'name' => $request->name
                                                  ]);

                                                  $request['user_id'] = $user->id;

                                              }



                                          } else {
                                              $request['user_id'] = $request->user('user')->id;
                                          }

                                      }



                } else if ($request->user_token) {

                    $request['user_token'] = $request->user_token;

                } else {
                    return response()->json(Validation::errorLang($lang));
                }

                $userAddress = UserAddress::create($request->all());

                $message = __('lang.created', [], $lang);

            } else {

                $userAddress = $request->all();
                $request['created'] = null;
                $request['id'] = null;

                $filtered = array_filter($request->all(), function ($element) {
                    return !is_array($element) && '' !== trim($element);
                });

                      UserAddress::where('id', $userAddress['id'])
                                    ->update(array_filter($filtered));

                                $userAddress = UserAddress::find($userAddress['id']);

                                $message = __('lang.updated', [], $lang);
                            }

                            $ua = UserAddress::with('user')->where('id', $userAddress->id)->first();

                            return Validation::success($request,
                                __('lang.address_message', ['message' => $message], $lang), $ua);


        } catch (\Exception $ex) {

            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function deleteAddress(Request $request, $id)
    {
        try {
            $lang = $request->header('language');

            $query = UserAddress::where('id', $id);

            if ($request->user('user')) {

                $query = $query->where('user_id', $request->user('user')->id);

            } else if ($request->user_token) {

                $query = $query->where('user_token', $request->user_token);

            } else {
                return response()->json(Validation::errorLang($lang));
            }

            $userAddress = $query->first();


            if (is_null($userAddress)) {
                return response()->json(Validation::nothingFoundLang($lang));
            }


            $order = Order::where('user_address_id', $id)->first();

            if ($order) {
                return response()->json(Validation::error($request->token,
                    __('lang.address_used', [], $lang)
                ));
            }


            if (UserAddress::where('id', $id)->delete()) {
                return Validation::success($request,
                    __('lang.address_message', ['message' => __('lang.deleted', [], $lang)], $lang),
                    $userAddress);
            }

            return response()->json(Validation::error($request->token, null, 'form', $lang));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function addresses(Request $request)
    {
        try {

            $lang = $request->header('language');

            $query = UserAddress::query();

            if ($request->q) {
                $query = $query->where('address_1', 'LIKE', "%{$request->q}%");
            }

            if ($request->user_id && $this->user) {

                $query = $query->where('user_id', $request->user_id);
                $query = $query->with('user');

            } else if ($request->user('user')) {

                $query = $query->where('user_id', $request->user('user')->id);
                $query = $query->with('user');

            } else if ($request->user_token) {

                $guestUser = GuestUser::where('user_token', $request->user_token)
                    ->first();

                if (!$guestUser) {
                    GuestUser::create([
                        'user_token' => $request->user_token,
                    ]);
                }


                $query = $query->where('user_token', $request->user_token);
                $query = $query->with('guest_user');

            } else {
                return response()->json(Validation::errorLang($lang));
            }


            if ($request->orderby && $request->type) {
                $query = $query->orderBy($request->orderby, $request->type);
            }

            $data = $query->paginate(100);


            if ($request->time_zone) {
                foreach ($data as $item) {
                    $item['created'] = Utils::formatDate(Utils::convertTimeToUSERzone($item->created_at, $request->time_zone));
                }
            } else {
                foreach ($data as $item) {
                    $item['created'] = Utils::formatDate($item->created_at);
                }
            }
            return response()->json(new Response($request->token, $data));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function vouchers(Request $request)
    {
        try {

            $lang = $request->header('language');

            $currentTime = Carbon::now()->format('Y-m-d H:i:s');


            $query = Voucher::query();
            $query = $query->where('end_time', '>=', $currentTime);
            $query = $query->where('start_time', '<=', $currentTime);
            $query = $query->orderBy($request->order_by, $request->type);
            $query = $query->where('status', Config::get('constants.status.PUBLIC'));


            if ($lang) {
                $query = $query->leftJoin('voucher_langs as pcl', function ($join) use ($lang) {
                    $join->on('pcl.voucher_id', '=', 'vouchers.id');
                    $join->where('pcl.lang', $lang);
                });
                $query = $query->select(array_merge(['vouchers.*'], Utils::langFallbacks('vouchers', ['title'], 'pcl')));


                if ($request->q) {
                    $query = $query->where('pcl.title', 'LIKE', "%{$request->q}%");
                }

            } else {

                if ($request->q) {
                    $query = $query->where('title', 'LIKE', "%{$request->q}%");
                }

            }


            $data = $query->paginate(Config::get('constants.frontend.PAGINATION'));

            if ($request->time_zone) {
                foreach ($data as $item) {
                    $item['start_time'] = Utils::formatDate(Utils::convertTimeToUSERzone($item->start_time, $request->time_zone),
                        Config::get('constants.dateTime.ONLY_DATE'));
                    $item['end_time'] = Utils::formatDate(Utils::convertTimeToUSERzone($item->end_time, $request->time_zone),
                        Config::get('constants.dateTime.ONLY_DATE'));
                    $item['created'] = Utils::formatDate(Utils::convertTimeToUSERzone($item->created_at, $request->time_zone));
                }

            } else {
                foreach ($data as $item) {
                    $item['start_time'] = Utils::formatDate($item->start_time, Config::get('constants.dateTime.ONLY_DATE'));
                    $item['end_time'] = Utils::formatDate($item->end_time, Config::get('constants.dateTime.ONLY_DATE'));
                    $item['created'] = Utils::formatDate($item->created_at);
                }
            }

            return response()->json(new Response($request->token, $data));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }
}
