<?php

namespace App\GP247\Plugins\MultiVendor\Admin\Controllers\Auth;

use App\GP247\Plugins\MultiVendor\Admin\Controllers\RootVendorController;
use App\GP247\Plugins\MultiVendor\Admin\Models\AdminVendorUser;
use GP247\Core\Models\AdminCountry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Validator;

class LoginController extends RootVendorController
{
    public function __construct()
    {
        parent::__construct();
    }
    /**
     * Show the login page.
     *
     * @return \Illuminate\Contracts\View\Factory|Redirect|\Illuminate\View\View
     */
    public function getLogin()
    {
        if ($this->guard()->check()) {
            return redirect($this->redirectPath());
        }
        return view($this->templatePathAdmin.'auth.login', ['title'=> gp247_language_render('multi_vendor.admin_login')]);
    }

    /**
     * Handle a login request.
     *
     * @param Request $request
     *
     * @return mixed
     */
    public function postLogin(Request $request)
    {
        // Check admin login
        if (admin()->user()) {
            return redirect(gp247_route_admin('vendor.login'));
        }

        $this->loginValidator($request->all())->validate();

        $credentials = $request->only([$this->username(), 'password']);
        $remember = $request->get('remember', false);

        if ($this->guard()->attempt($credentials, $remember)) {
            // Check if vendor user has store_id
            $vendor = $this->guard()->user();
            if (empty($vendor->store_id)) {
                // Logout the user if store_id is null
                $this->guard()->logout();
                return back()->withInput()->withErrors([
                    $this->username() => gp247_language_render('multi_vendor.store_id_required'),
                ]);
            }
            return $this->sendLoginResponse($request);
        }
        return back()->withInput()->withErrors([
            $this->username() => $this->getFailedLoginMessage(),
        ]);
    }

    /**
     * Get a validator for an incoming login request.
     *
     * @param array $data
     *
     * @return \Illuminate\Contracts\Validation\Validator
     */
    protected function loginValidator(array $data)
    {
        return Validator::make($data, [
            $this->username() => 'required',
            'password' => 'required',
        ]);
    }

    /**
     * User logout.
     *
     * @return Redirect
     */
    public function getLogout(Request $request)
    {
        $this->guard()->logout();

        $request->session()->invalidate();

        return redirect($this->redirectPath());
    }

    public function getSetting()
    {
        $vendor = vendor()->user();
        if ($vendor === null) {
            return 'no data';
        }
        $data = [
            'title'             => gp247_language_render('action.edit'),
            'subTitle'          => '',
            'title_description' => '',
            'icon'              => 'fa fa-edit',
            'vendor'              => $vendor,
            'countries'         => (new AdminCountry)->getCodeAll(),
            'url_action'        => gp247_route_admin('vendor.postSetting'),

        ];
        return view($this->plugin->appPath.'::Admin.auth.setting')
            ->with($data);
    }

    /** What a vendor changes on the account page. WHY a list: the store and the state of the account belong to the marketplace. */
    private const ACCOUNT_FIELDS = ['first_name', 'last_name', 'phone', 'postcode', 'email', 'address1', 'address2', 'country', 'password'];

    /** Fields never sent back to the browser. */
    private const PASSWORD_FIELDS = ['password', 'password_confirmation', 'current_password'];

    private const CURRENT_PASSWORD_TRIES = 5;

    /**
     * Whether the person at the keyboard knows the password of the signed-in account: an open
     * session alone must not be enough to take the account over.
     *
     * @param AdminVendorUser|\App\GP247\Plugins\MultiVendor\Models\VendorUser $vendor
     * @param string $typed
     * @return string|null Why not, or null when the password is right.
     *
     * @aidlc-unit multi-vendor-pro
     * @aidlc-story US-multi-vendor-vendor-account-safe
     */
    private function currentPasswordError($vendor, #[\SensitiveParameter] string $typed): ?string
    {
        if ($typed === '') {
            return gp247_language_quickly('multi_vendor.current_password_required', 'Enter your current password to change the password or the e-mail.');
        }
        $key = 'vendor-current-password:' . $vendor->id;
        if (RateLimiter::tooManyAttempts($key, self::CURRENT_PASSWORD_TRIES)) {
            return str_replace(':seconds', (string) RateLimiter::availableIn($key), gp247_language_quickly('multi_vendor.current_password_throttled', 'Too many tries. Wait :seconds seconds.'));
        }
        // An account set before core 3.12 may hold the hash of the encoded form of its password.
        if (!\GP247\Core\Support\Password\LegacyEncodedPassword::matchesEitherForm($typed, (string) $vendor->password)) {
            RateLimiter::hit($key, 60);

            return gp247_language_quickly('multi_vendor.current_password_wrong', 'The current password is not correct.');
        }
        RateLimiter::clear($key);

        return null;
    }

    public function putSetting()
    {
        $vendor = vendor()->user();

        $arraycountry = (new AdminCountry)->pluck('code')->toArray();

        $data = request()->all();
        $validate = [
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'password' => array_merge(\App\GP247\Plugins\MultiVendor\Support\VendorPasswordPolicy::rules(false), ['confirmed']),
            'email' => 'nullable|string|email|max:255|unique:"'.AdminVendorUser::class.'",email,'.$vendor['id'].',id',
        ];
        $validate['address1'] = 'nullable|string|max:100';
        $validate['address2'] = 'nullable|string|max:100';
        $validate['postcode'] = 'nullable|min:5';
        $validate['country'] = 'nullable|string|min:2|in:'. implode(',', $arraycountry);
        $validate['phone'] = 'nullable';

        $messages = [
            'last_name.required'   => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.last_name')]),
            'first_name.required'  => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.first_name')]),
            'email.required'       => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.email')]),
            'password.required'    => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.password')]),
            'address1.required'    => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.address1')]),
            'address2.required'    => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.address2')]),
            'phone.required'       => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.phone')]),
            'country.required'     => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.country')]),
            'postcode.required'    => gp247_language_render('validation.required', ['attribute'=> gp247_language_render('multi_vendor.postcode')]),
            'email.email'          => gp247_language_render('validation.email', ['attribute'=> gp247_language_render('multi_vendor.email')]),
            'phone.regex'          => gp247_language_render('multi_vendor.phone_regex'),
            'postcode.min'         => gp247_language_render('validation.min', ['attribute'=> gp247_language_render('multi_vendor.postcode')]),
            'password.confirmed'   => gp247_language_render('validation.confirmed', ['attribute'=> gp247_language_render('multi_vendor.password')]),
            'password.min'         => gp247_language_render('validation.min', ['attribute'=> gp247_language_render('multi_vendor.password')]),
            'country.min'          => gp247_language_render('validation.min', ['attribute'=> gp247_language_render('multi_vendor.country')]),
            'first_name.max'       => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('multi_vendor.first_name')]),
            'email.max'            => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('multi_vendor.email')]),
            'address1.max'         => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('multi_vendor.address1')]),
            'address2.max'         => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('multi_vendor.address2')]),
            'last_name.max'        => gp247_language_render('validation.max', ['attribute'=> gp247_language_render('multi_vendor.last_name')]),
        ];

        $validator = Validator::make($data, $validate, $messages);

        if ($validator->fails()) {
            return redirect()->back()
                ->withErrors($validator)
                ->withInput(request()->except(self::PASSWORD_FIELDS));
        }

        $current = is_string($data['current_password'] ?? null) ? $data['current_password'] : '';
        $data = array_intersect_key($data, array_flip(self::ACCOUNT_FIELDS));
        $data['email'] = strtolower((string) ($data['email'] ?? ''));
        if ($data['email'] === '') {
            // The e-mail is what the vendor signs in with: an empty field keeps it.
            unset($data['email']);
        }
        // WHY the e-mail too: password reset links go to it.
        $needsPassword = !empty($data['password']) || (isset($data['email']) && $data['email'] !== strtolower((string) $vendor->email));
        if ($needsPassword) {
            $problem = $this->currentPasswordError($vendor, $current);
            if ($problem !== null) {
                return redirect()->back()
                    ->withErrors(['current_password' => $problem])
                    ->withInput(request()->except(self::PASSWORD_FIELDS));
            }
        }

        if (!empty($data['password'])) {
            $data['password'] = gp247_password_hash($data['password']);
        } else {
            unset($data['password']);
        }
        $saved = $vendor->getConnection()->transaction(function () use ($vendor, $data, $needsPassword): bool {
            // WHY: the current password was checked against the row as it was read; only write while
            // the account still has that very password.
            if ($needsPassword) {
                $stored = AdminVendorUser::query()->whereKey($vendor->getKey())->lockForUpdate()->toBase()->value('password');
                if (!hash_equals((string) $vendor->getRawOriginal('password'), (string) $stored)) {
                    return false;
                }
            }
            $vendor->update(gp247_clean($data, ['password']));

            return true;
        });
        if (!$saved) {
            return redirect()->back()
                ->withErrors(['current_password' => gp247_language_quickly('multi_vendor.current_password_wrong', 'The current password is not correct.')])
                ->withInput(request()->except(self::PASSWORD_FIELDS));
        }

        return redirect()->route('vendor_admin.home')->with('success', gp247_language_render('action.edit_success'));

    }

    /**
     * @return string|\Symfony\Component\Translation\TranslatorInterface
     */
    protected function getFailedLoginMessage()
    {
        return lang::has('auth.failed')
        ? gp247_language_render('admin.failed')
        : 'These credentials do not match our records.';
    }

    /**
     * Get the post login redirect path.
     *
     * @return string
     */
    protected function redirectPath()
    {
        return gp247_route_admin('vendor_admin.home');
    }

    /**
     * Send the response after the user was authenticated.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response
     */
    protected function sendLoginResponse(Request $request)
    {

        $request->session()->regenerate();

        return redirect()->intended($this->redirectPath())->with(['success' => gp247_language_render('admin.login_successful')]);
    }

    /**
     * Get the login username to be used by the controller.
     *
     * @return string
     */
    protected function username()
    {
        return 'email';
    }

    /**
     * Get the guard to be used during authentication.
     *
     * @return \Illuminate\Contracts\Auth\StatefulGuard
     */
    protected function guard()
    {
        return Auth::guard('vendor');
    }

}
