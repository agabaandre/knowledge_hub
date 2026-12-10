<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\NotDisposableEmail;
use App\Repositories\AuthorsRepository;
use App\Repositories\UsersRepository;
use App\Services\SocialLoginService;
use App\Support\OAuthAccountSecurity;
use App\Support\PostLoginRedirect;
use App\Support\SsoConfig;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Laravel\Socialite\Facades\Socialite;

class AuthController extends Controller
{
    private $usersRepo, $authorsRepo,$socialLoginService;

    public function __construct( UsersRepository $usersRepo, AuthorsRepository $authorsRepo,SocialLoginService $socialLoginService)
    {
        $this->usersRepo       = $usersRepo;
        $this->authorsRepo     = $authorsRepo;
        $this->socialLoginService = $socialLoginService;
    }

    public function register(Request $request){


        $request->validate([
            'firstname'=> ['required', 'string', 'max:255'],
            'lastname' => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users', new NotDisposableEmail()],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'country_id' => ['required'],
            'preferences' => ['required', 'array', 'min:1'],
            'job' => ['exclude_if:job_missing,1', 'required_without:job_title_custom', 'nullable', 'string', 'max:255'],
            'job_title_custom' => ['nullable', 'string', 'max:255'],
           // 'g-recaptcha-response'=>'required' //|captcha
        ],[
          //  'g-recaptcha-response.required' => 'Please complete the CAPTCHA to proceed.',
            //'g-recaptcha-response.captcha' => 'Captcha verification failed, please try again.',
        ]);

        // Every failure path must flash the submitted values back (passwords
        // excepted) so the visitor never retypes the whole form.
        $keepInput = $request->except(['password', 'password_confirmation']);

        if (\App\Models\BannedEmail::isBanned($request->input('email'))) {
            return back()->withInput($keepInput)->with([
                'alert_class' => 'danger',
                'alert' => 'This email address cannot be used to register.',
            ]);
        }

        try {
            $saved = $this->usersRepo->save($request);
        } catch (\Throwable $e) {
            \Log::error('Registration failed', ['email' => (string) $request->input('email'), 'error' => $e->getMessage()]);

            return back()->withInput($keepInput)->with([
                'alert_class' => 'danger',
                'alert' => 'Registration could not be completed. Please try again — your details below have been kept.',
            ]);
        }

        if ($saved) {
            \App\Support\AuthEventLogger::trackAccountCreation($request, $saved);

            return back()->with([
                'alert_class' => 'success',
                'alert' => $saved->is_verified
                    ? 'Registration successful! Your account has been activated. You can now login.'
                    : 'Registration successful! We have sent a verification link to your email — please click it to activate your account before logging in.',
            ]);
        }

        return back()->withInput($keepInput)->with([
            'alert_class' => 'danger',
            'alert' => 'Request failed try again',
        ]);
    }

    public function verifyAccount($token)
    {
        $verifiedUser = $this->usersRepo->user_by_token($token);
  
        $message = 'Sorry your email cannot be identified.';
  
        if(!is_null($verifiedUser) ){

            $user = $verifiedUser;
              
            if(!$user->email_verified_at) {

                $user->email_verified_at = 1;
                $user->save();

                $this->authorsRepo->save($user->name);
                $message = "Your e-mail is verified. You can now login.";

            } else {
                $message = "Your e-mail is already verified. You can continuee to login.";
            }
        }
  
      return redirect()->route('login')->with('message', $message);
    }

    
    public function update_profile(Request $request){

        $val_rules = [
            'first_name' => 'required',
            'last_name' => 'required',
            'email' => 'required',
            'preferences' => 'required',
            'country_id' => 'required',
            'id' => 'required',
            'phone_number' => ['nullable', 'string', 'max:64'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,gif,webp', 'max:5120'],
            'gender' => ['nullable', 'in:male,female'],
        ];

        $request->validate($val_rules);

        $saved   = $this->usersRepo->save($request);

        $message = ($saved)?'Profile update successfully':'Request failed try again';

        $data['alert_class'] = ($saved)?'success':'danger';
        $data['message']     = $data['alert']= $message;
        $data['status']      = 200;

        $response = back()->with($data);

        // Persist UI locale the same way as the header selector (cookie + app locale).
        if ($saved && $request->filled('langauge')) {
            $locale = \App\Models\SiteLanguage::normalizeLocaleCode((string) $request->input('langauge'));
            $supported = \App\Models\SiteLanguage::activeLocaleCodes();
            if ($locale !== null && in_array($locale, $supported, true)) {
                \Illuminate\Support\Facades\App::setLocale($locale);
                $cookieName = (string) config('supported_locales.locale_cookie', 'khub_locale');
                $cookieMinutes = (int) config('supported_locales.locale_cookie_minutes', 525600);
                $cookiePath = (string) config('supported_locales.cookie_path', '/');
                $basePath = $request->getBasePath();
                if (is_string($basePath) && $basePath !== '' && $basePath !== '/') {
                    $cookiePath = rtrim($basePath, '/').'/';
                }
                $response->cookie(
                    $cookieName,
                    $locale,
                    $cookieMinutes,
                    $cookiePath,
                    null,
                    cookie_secure_flag(),
                    true,
                    false,
                    config('session.same_site', 'lax')
                );
            }
        }

        return $response;
    }

    public function update_password(Request $request){

        $val_rules =[
            'old_pass'=>'required',
            'password' => 'min:6|required_with:password_confirmation|same:password_confirmation',
            'password_confirmation' => 'min:6'
        ];

        $credentials =['email'=>current_user()->email, 'password'=>$request->old_pass];

        if(Auth::attempt($credentials)){
            $saved   = $this->usersRepo->update_password($request);
        }else{
            $saved = false;
        }
        
        $message = ($saved)?'Password update successful':'Request failed, provided current password is incorrect';

        $data['alert_class'] = ($saved)?'success':'danger';
        $data['message']     = $data['alert']= $message;
        $data['status']      = 200;

        return back()->with($data);
    }

    public function microsoftLogin(Request $request)
    {
        SsoConfig::ensureRuntimeConfig();

        if ($denied = OAuthAccountSecurity::redirectIfOAuthDenied($request, 'microsoft')) {
            return $denied;
        }

        try {
            $socialUser = Socialite::driver('microsoft')->user();

            $email = OAuthAccountSecurity::normalizedProviderEmail($socialUser->getEmail());
            if (! $email) {
                \Log::warning('Microsoft Login: missing or invalid email from token response');

                return redirect('/login')
                    ->with('alert_class', 'danger')
                    ->with('alert', 'Unable to retrieve a valid email from Microsoft. Please try again.');
            }

            $user_exists = User::where('email', $email)->first();

            if ($user_exists) {
                if ($deny = OAuthAccountSecurity::oauthLoginDeniedMessage($user_exists, OAuthAccountSecurity::canonicalOAuthProvider('microsoft'))) {
                    \Log::warning('OAuth login blocked: provider or auth method mismatch', [
                        'email' => $email,
                        'attempted_provider' => 'microsoft',
                        'stored_provider' => $user_exists->social_provider,
                        'is_social_login' => $user_exists->is_social_login,
                    ]);

                    return redirect('/login')
                        ->with('alert_class', 'danger')
                        ->with('alert', $deny);
                }
            }

            // Check if the user already exists in the database
            // If not, create a new user using the social login service
            // The service will auto-create and assign to Africa CDC Staff community

            if ($user_exists) :
                $user = $user_exists;
                $canonicalProvider = OAuthAccountSecurity::canonicalOAuthProvider('microsoft');
                if (!$user->is_social_login) {
                    $user->is_social_login = 1;
                    $user->social_provider = $canonicalProvider;
                } elseif (empty($user->social_provider)) {
                    $user->social_provider = $canonicalProvider;
                }
                // Activate existing users on SSO login; verification is
                // enforced separately by requireVerifiedEmail().
                if ($user->status != 1) {
                    $user->status = 1;
                }

                // Update photo from Microsoft if available and user doesn't have one
                try {
                    $microsoftPhoto = null;
                    if (method_exists($socialUser, 'getAvatar')) {
                        $microsoftPhoto = $socialUser->getAvatar();
                    }
                    if (!$microsoftPhoto) {
                        $rawUser = method_exists($socialUser, 'getRaw') ? $socialUser->getRaw() : null;
                        if ($rawUser) {
                            if (is_array($rawUser)) {
                                $microsoftPhoto = $rawUser['photo'] ?? $rawUser['picture'] ?? null;
                            } elseif (is_object($rawUser)) {
                                $microsoftPhoto = $rawUser->photo ?? $rawUser->picture ?? null;
                            }
                        }
                    }
                    
                    // Update photo if Microsoft has one and user doesn't have an external photo
                    $safePhoto = OAuthAccountSecurity::sanitizeStoredAvatarUrl($microsoftPhoto);
                    if ($safePhoto && (empty($user->photo) || ! $user->is_photo_external)) {
                        $user->photo = $safePhoto;
                        $user->is_photo_external = 1;
                    }
                } catch (\Exception $e) {
                    \Log::warning('Failed to update Microsoft photo for existing user', ['error' => $e->getMessage()]);
                }

                $user->save();
            else:
                // Auto-create new user and assign to community
                $user = $this->socialLoginService->microsoftCallback($socialUser);
                
                if (!$user || !$user->id) {
                    \Log::error("Microsoft Login Error: Failed to create user", [
                        'email' => $email,
                        'name' => $socialUser->getName()
                    ]);
                    return redirect('/login')
                        ->with('alert_class', 'danger')
                        ->with('alert', 'Failed to create your account. Please try again or contact support.');
                }
                
                \Log::info("Microsoft Login: New user created and auto-assigned to community", [
                    'user_id' => $user->id,
                    'email' => $user->email
                ]);
            endif;

            $this->rememberSocialSubject($user, 'microsoft', $socialUser);
            if ($blocked = $this->requireVerifiedEmail($user)) {
                return $blocked;
            }
            Auth::login($user, false);
            $request->session()->regenerate();

            if (! $user->country_id) {
                $data['alert_class'] = 'success';
                $data['message']     = "Please complete your profile";
                $data['status']      = 200;
                $redirect_to = "/account";
            } else {
                $redirect_to = "/";
                $data = [];
            }

            return $redirect_to === '/account'
                ? redirect($redirect_to)->with($data)
                : PostLoginRedirect::intended($redirect_to)->with($data);
        } catch (\Exception $e) {
            \Log::error('Microsoft Login Exception: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return redirect('/login')
                ->with('alert_class', 'danger')
                ->with('alert', 'Microsoft sign-in could not be completed. Please try again.');
        }
    }


    public function googleLogin(Request $request)
    {
        SsoConfig::ensureRuntimeConfig();

        if ($denied = OAuthAccountSecurity::redirectIfOAuthDenied($request, 'google')) {
            return $denied;
        }

        if (! $request->filled('code')) {
            \Log::warning('Google Login: missing authorization code');

            return redirect('/login')
                ->with('alert_class', 'danger')
                ->with('alert', 'Google sign-in could not be completed. Please try again.');
        }

        try {
            $socialUser = Socialite::driver('google')->user();

            $email = OAuthAccountSecurity::normalizedProviderEmail($socialUser->getEmail());
            if (! $email) {
                \Log::warning('Google Login: invalid or missing email from token response');

                return redirect('/login')
                    ->with('alert_class', 'danger')
                    ->with('alert', 'Unable to retrieve a valid email from Google. Please try again.');
            }

            $user_exists = User::where('email', $email)->first();

            if ($user_exists) {
                if ($deny = OAuthAccountSecurity::oauthLoginDeniedMessage($user_exists, OAuthAccountSecurity::canonicalOAuthProvider('google'))) {
                    \Log::warning('OAuth login blocked: provider or auth method mismatch', [
                        'email' => $email,
                        'attempted_provider' => 'google',
                        'stored_provider' => $user_exists->social_provider,
                        'is_social_login' => $user_exists->is_social_login,
                    ]);

                    return redirect('/login')
                        ->with('alert_class', 'danger')
                        ->with('alert', $deny);
                }
            }

            if ($user_exists) {
                $user = $user_exists;
                $canonicalProvider = OAuthAccountSecurity::canonicalOAuthProvider('google');
                if (! $user->is_social_login) {
                    $user->is_social_login = 1;
                    $user->social_provider = $canonicalProvider;
                } elseif (empty($user->social_provider)) {
                    $user->social_provider = $canonicalProvider;
                }
                if ($user->status != 1) {
                    $user->status = 1;
                }
                $user->save();
            } else {
                $user = $this->socialLoginService->googleCallback($socialUser);
                if (! $user || ! $user->id) {
                    return redirect('/login')
                        ->with('alert_class', 'danger')
                        ->with('alert', 'Failed to create your account. Please try again or contact support.');
                }
            }

            $this->rememberSocialSubject($user, 'google', $socialUser);
            if ($blocked = $this->requireVerifiedEmail($user)) {
                return $blocked;
            }
            Auth::login($user, false);
            $request->session()->regenerate();

            if (! $user->country_id) {
                $data['alert_class'] = 'success';
                $data['message'] = 'Please complete your profile';
                $data['status'] = 200;
                $redirect_to = '/account';
            } else {
                $redirect_to = '/';
                $data = [];
            }

            return $redirect_to === '/account'
                ? redirect($redirect_to)->with($data)
                : PostLoginRedirect::intended($redirect_to)->with($data);
        } catch (\Exception $e) {
            \Log::error('Google Login Exception: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return redirect('/login')
                ->with('alert_class', 'danger')
                ->with('alert', 'Google sign-in could not be completed. Please try again.');
        }
    }

    public function linkedinLogin(Request $request)
    {
        SsoConfig::ensureRuntimeConfig();

        if ($denied = OAuthAccountSecurity::redirectIfOAuthDenied($request, 'linkedin')) {
            return $denied;
        }

        try {
            if (! $request->filled('code')) {
                \Log::warning('LinkedIn Login: no authorization code');

                return redirect('/login')
                    ->with('alert_class', 'danger')
                    ->with('alert', 'LinkedIn authorization failed. Please try again.');
            }

            $socialUser = Socialite::driver('linkedin-openid')->user();

            $email = OAuthAccountSecurity::normalizedProviderEmail($socialUser->getEmail());
            if (! $email) {
                \Log::warning('LinkedIn Login: invalid or missing email from token response');

                return redirect('/login')
                    ->with('alert_class', 'danger')
                    ->with('alert', 'Unable to retrieve a valid email from LinkedIn. Please ensure you grant email permission.');
            }

            $user_exists = User::where('email', $email)->first();

            if ($user_exists) {
                if ($deny = OAuthAccountSecurity::oauthLoginDeniedMessage($user_exists, OAuthAccountSecurity::canonicalOAuthProvider('linkedin'))) {
                    \Log::warning('OAuth login blocked: provider or auth method mismatch', [
                        'email' => $email,
                        'attempted_provider' => 'linkedin',
                        'stored_provider' => $user_exists->social_provider,
                        'is_social_login' => $user_exists->is_social_login,
                    ]);

                    return redirect('/login')
                        ->with('alert_class', 'danger')
                        ->with('alert', $deny);
                }
            }

            if ($user_exists) :
                $user = $user_exists;
                $canonicalProvider = OAuthAccountSecurity::canonicalOAuthProvider('linkedin');
                if (!$user->is_social_login) {
                    $user->is_social_login = 1;
                    $user->social_provider = $canonicalProvider;
                } elseif (empty($user->social_provider)) {
                    $user->social_provider = $canonicalProvider;
                }
                // Activate existing users on SSO login; verification is
                // enforced separately by requireVerifiedEmail().
                if ($user->status != 1) {
                    $user->status = 1;
                }

                // Update photo from LinkedIn if available and user doesn't have one
                try {
                    $linkedinPhoto = null;
                    if (method_exists($socialUser, 'getAvatar')) {
                        $linkedinPhoto = $socialUser->getAvatar();
                    }
                    if (! $linkedinPhoto) {
                        $rawUser = method_exists($socialUser, 'getRaw') ? $socialUser->getRaw() : null;
                        if ($rawUser) {
                            if (is_array($rawUser)) {
                                $linkedinPhoto = $rawUser['profilePicture'] ?? $rawUser['profile_picture'] ?? null;
                            } elseif (is_object($rawUser)) {
                                $linkedinPhoto = $rawUser->profilePicture ?? $rawUser->profile_picture ?? null;
                            }
                        }
                    }

                    $linkedinPhoto = OAuthAccountSecurity::sanitizeStoredAvatarUrl($linkedinPhoto);

                    // Update photo if LinkedIn has one and user doesn't have an external photo
                    if ($linkedinPhoto && (empty($user->photo) || ! $user->is_photo_external)) {
                        $user->photo = $linkedinPhoto;
                        $user->is_photo_external = 1;
                    }
                } catch (\Exception $e) {
                    \Log::warning('Failed to update LinkedIn photo for existing user', ['error' => $e->getMessage()]);
                }
                
                $user->save();
                \Log::info("LinkedIn Login: Existing user found and activated", [
                    'user_id' => $user->id,
                    'email' => $user->email
                ]);
            else:
                // Auto-create new user
                $user = $this->socialLoginService->linkedinCallback($socialUser);
                
                if (!$user || !$user->id) {
                    \Log::error("LinkedIn Login Error: Failed to create user", [
                        'email' => $email,
                        'name' => $socialUser->getName()
                    ]);
                    return redirect('/login')
                        ->with('alert_class', 'danger')
                        ->with('alert', 'Failed to create your account. Please try again or contact support.');
                }
                
                \Log::info("LinkedIn Login: New user created", [
                    'user_id' => $user->id,
                    'email' => $user->email
                ]);
            endif;

            $this->rememberSocialSubject($user, 'linkedin', $socialUser);
            if ($blocked = $this->requireVerifiedEmail($user)) {
                return $blocked;
            }
            Auth::login($user, false);
            $request->session()->regenerate();

            if (! $user->country_id) {
                $data['alert_class'] = 'success';
                $data['message'] = 'Please complete your profile';
                $data['status'] = 200;
                $redirect_to = '/account';
            } else {
                $redirect_to = '/';
                $data = [];
            }

            return $redirect_to === '/account'
                ? redirect($redirect_to)->with($data)
                : PostLoginRedirect::intended($redirect_to)->with($data);
        } catch (\Exception $e) {
            \Log::error('LinkedIn Login Exception: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return redirect('/login')
                ->with('alert_class', 'danger')
                ->with('alert', 'LinkedIn sign-in could not be completed. Please try again.');
        }
    }


    /**
     * When mail delivery works, social sign-in requires a verified email just
     * like the form; the link is emailed and the user stays logged out until
     * they click it. When mail cannot be delivered, accounts auto-verify so
     * nobody is locked out. Returns a redirect when login must be blocked.
     */
    private function requireVerifiedEmail(User $user)
    {
        if ($user->is_verified && $user->email_verified_at) {
            return null;
        }

        if (! \App\Support\EmailDeliverability::canSendEmail()) {
            $user->is_verified = 1;
            $user->email_verified_at = $user->email_verified_at ?: \Carbon\Carbon::now();
            $user->verification_token = null;
            $user->save();

            return null;
        }

        // A brand-new signup was already emailed its link by UsersRepository;
        // only mint and send one here when none exists yet.
        if (empty($user->verification_token)) {
            $user->verification_token = \Illuminate\Support\Str::random(64);
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'verification_sent_at')) {
                $user->verification_sent_at = \Carbon\Carbon::now();
            }
            $user->save();

            $req = new Request();
            $req->merge(['email' => $user->email]);
            $this->usersRepo->send_email($req, $user->verification_token);
        }

        return redirect('/login')
            ->with('alert_class', 'warning')
            ->with('alert', 'Please verify your email address to finish signing in. A verification link has been sent to '.$user->email.' — check your inbox (and spam folder), or request a new link below.');
    }

    /**
     * Login-page "resend verification link" option for unverified accounts.
     * The response never reveals whether an account exists.
     */
    public function resendVerification(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        try {
            $this->usersRepo->resend_verification((string) $request->input('email'));
        } catch (\Throwable $e) {
            \Log::error('Verification resend failed', ['error' => $e->getMessage()]);
        }

        return back()->with([
            'alert_class' => 'success',
            'alert' => 'If an unverified account exists for that email, a new verification link has been sent. It is valid for '.\App\Repositories\UsersRepository::VERIFICATION_LINK_TTL_HOURS.' hours.',
        ]);
    }

    /**
     * Persist the provider subject so future sign-ins match on it, not on email.
     */
    private function rememberSocialSubject(User $user, string $provider, $socialUser): void
    {
        try {
            $subject = (string) (method_exists($socialUser, 'getId') ? $socialUser->getId() : '');
            if ($subject === '' || ! $user->id) {
                return;
            }
            \App\Models\SocialAccount::updateOrCreate(
                ['provider' => $provider, 'provider_user_id' => $subject],
                ['user_id' => $user->id, 'email' => (string) $user->email, 'last_login_at' => \Carbon\Carbon::now()]
            );
        } catch (\Throwable $e) {
            \Log::warning('Could not record social account subject', ['provider' => $provider, 'error' => $e->getMessage()]);
        }
    }
}
