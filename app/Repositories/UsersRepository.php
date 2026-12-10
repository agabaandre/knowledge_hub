<?php
namespace App\Repositories;

use App\Jobs\SendMailJob;
use App\Models\Author;
use App\Models\Country;
use App\Models\GeoCoverage;
use App\Models\JobTitle;
use App\Models\User;
use App\Models\UserPreference;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mail;
use Laravel\Passport\Token;
use App\Models\CommunityOfPracticeMembers;
use App\Support\SafeUpload;

class UsersRepository {

    /**
     * Convert string to camel case (Title Case)
     */
    private function toCamelCase($str) {
        if (empty($str)) {
            return '';
        }
        // Convert to lowercase, then capitalize first letter of each word
        return Str::title(Str::lower(trim($str)));
    }

    /** How long an emailed verification link stays valid. */
    public const VERIFICATION_LINK_TTL_HOURS = 24;

    /** Minimum wait between verification emails for one account. */
    public const VERIFICATION_RESEND_COOLDOWN_SECONDS = 60;

    /** Most verification emails one account may receive per day. */
    public const VERIFICATION_RESEND_MAX_PER_DAY = 5;

    public function save(Request $request,$is_social=false){

        $verification_token = null;

        $user = ($is_social)?User::where('email',$request->email)->first():(($request->id)?User::find($request->id):new User());

        if(!$user)
            $user =  new User();

        if (! $is_social && ! $user->id) {
            $user->is_social_login = false;
            $user->social_provider = null;
        }

        //don't update these values for social signups account edits
        if( (!$user->id || ($user->id && !$user->is_social_login))){

            $firstname = $request->firstname ?? $request->first_name;
            $lastname = $request->lastname ?? $request->last_name;
            
            if($firstname && $lastname) {
                $user->name          = $firstname." ".$lastname;
                $user->first_name    = $firstname;
                $user->last_name     = $lastname;
            }
            
            if($request->email)
                $user->email         = $request->email;

        }

        // Country is chosen on the account profile (or registration), never from OAuth—we do not merge country_id in social callbacks.
        if ($request->exists('country_id')) {
            $countryId = $request->input('country_id');
            $isEmpty = ($countryId === null || $countryId === '');
            if (! $isEmpty) {
                $user->country_id = $countryId;
            } elseif (! $is_social || ! $user->exists) {
                $user->country_id = null;
            }
        } elseif ($request->has('country')) {
            $countryId = $request->input('country');
            $user->country_id = $countryId !== '' ? $countryId : $user->country_id;
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'gender')) {
            $gender = $request->input('gender');
            $user->gender = in_array($gender, ['male', 'female'], true) ? $gender : null;
        }

        $user->phone_number  = ($request->phone ?? $request->phone_number)?($request->phone ?? $request->phone_number):$user->phone_number;
        
        // Handle job_title with camel case transformation
        // Backward compatibility: if job is posted as numeric ID, resolve to JobTitle name.
        $jobInput = $request->job_title_custom ?? $request->job_title ?? $request->job ?? null;
        if (is_string($jobInput) && ctype_digit(trim($jobInput))) {
            $resolvedName = JobTitle::query()->whereKey((int) $jobInput)->value('name');
            if ($resolvedName) {
                $request->merge(['job' => $resolvedName, 'job_title' => $resolvedName, 'job_title_custom' => $resolvedName]);
            }
        }

        if($request->job_title_custom) {
            $user->job_title = $this->toCamelCase($request->job_title_custom);
        } elseif($request->job_title) {
            $user->job_title = $this->toCamelCase($request->job_title);
        } elseif($request->job) {
            $user->job_title = $this->toCamelCase($request->job);
        } elseif($user->job) {
            $user->job_title = $this->toCamelCase($user->job);
        }
        
        // Handle organization_name with camel case transformation
        if($request->organization_name) {
            $user->organization_name = $this->toCamelCase($request->organization_name);
        }
        
        $user->orcid         = ($request->orcid)?$request->orcid:$user->orcid; 
        $user->is_photo_external = ($request->is_photo_external)?$request->is_photo_external:$user->is_photo_external;
        if($user->is_photo_external==null)
        $user->is_photo_external = false;


        if(!$is_social || ($user->id && !$user->is_social_login)){

            if ($request->filled('password')) {
                $user->password = Hash::make($request->password);
            }

            // New accounts verify by emailed link when mail can be delivered;
            // auto-verify only when no working mail channel exists. Profile
            // edits never touch verification state.
            if (! $user->exists) {
                $verification_token = $this->applyNewAccountVerification($user);
            }
        }
        else{

            //for login
            if(!$user->id){
                $existing_user = $this->find_by_email($request->email,true);
                if($existing_user)
                    return $existing_user;
            }

            //else, it's signup or account edit
             
            $user->is_social_login    = 1;
            $user->social_provider    = $request->social_provider;
            $user->is_photo_external  = false;
            
            // Social signups verify by emailed link too, exactly like the form;
            // auto-verify only when no working mail channel exists.
            if (! $user->exists) {
                $verification_token = $this->applyNewAccountVerification($user);
            }

            if($request->photo){
                $user->photo = $request->photo;
                $user->is_photo_external = true;
            }

        }
        
        if($request->hasFile( 'photo')):
            $file = $request->file('photo');
            $storagePath = hub_storage_path('uploads/users');
            $file_path = SafeUpload::move($file, $storagePath, SafeUpload::IMAGES, 'photo');
            $user->photo  = $file_path;
            $user->is_photo_external  = false;
        endif;

        // Handle subscription preference
        if($request->has('is_subscribed')) {
            $user->is_subscribed = $request->is_subscribed ? true : false;
        } elseif($request->subscribe) {
            $user->is_subscribed = ($request->subscribe=="on")?true:false;
        }

        if($request->author_id)
        $user->author_id= $request->author_id;

        // Save language preference - always update if provided (even if empty string)
        if($request->has('langauge')) {
            $user->langauge = $request->langauge;
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'theme_preference') && $request->has('theme_preference')) {
            $user->theme_preference = in_array($request->theme_preference, ['light', 'dark', 'system']) ? $request->theme_preference : 'light';
        }

        if ($request->has('level_id')) {
            $actor = auth()->user();
            if ($actor && $actor->can('alter_access_levels')) {
                $levelId = $request->input('level_id');
                $user->access_level_id = ($levelId === null || $levelId === '') ? null : (int) $levelId;
            }
        }

        if (! $user->exists && ! $user->created_at) {
            $user->created_at = Carbon::now();
        }

        $user_saved = ($user->id)?$user->update():$user->save();
        $user = User::find($user->id);

        if ($user) {
            try {
                if ((! $user->author_id || ! Author::find((int) $user->author_id)) && ! $request->filled('author_id')) {
                    app(\App\Repositories\AuthorsRepository::class)->ensureAuthorForUser($user);
                    $user->refresh();
                }
            } catch (\Throwable $ex) {
                \Log::error('Error creating author for user', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $ex->getMessage(),
                ]);
                // Fail registration loudly; don't break profile/OAuth updates.
                if (! $request->filled('id') && ! $is_social) {
                    throw $ex;
                }
            }
        }

        if ($verification_token && $user) {
            try {
                $this->send_email($request, $verification_token);
            } catch (\Throwable $e) {
                \Log::error('Verification email dispatch failed', ['email' => $user->email, 'error' => $e->getMessage()]);
            }
        }

        if($request->preferences){

            $user->preferences()->delete();
            @$this->save_preferences($user->id,$request->preferences);
        }

        if($request->communities){

            //$user->communities()->delete();
            //@$this->save_communities($user->id,$request->communities);
        }
        
        // Auto-enroll Africa CDC staff based on email domain
        try{
            if ($user && !empty($user->email) && preg_match('/@africacdc\.org$/i', $user->email)) {
                $africaCDCCommunityId = 31; // Africa CDC Staff
                $exists = CommunityOfPracticeMembers::where('user_id', $user->id)
                    ->where('community_of_practice_id', $africaCDCCommunityId)
                    ->exists();
                if (!$exists) {
                    $member = new CommunityOfPracticeMembers();
                    $member->user_id = $user->id;
                    $member->community_of_practice_id = $africaCDCCommunityId;
                    $member->is_approved = 1;
                    $member->save();
                }
            }
        }catch(\Exception $e){
            \Log::warning('Auto-enroll Africa CDC Staff failed', ['user_id'=>$user->id ?? null, 'error'=>$e->getMessage()]);
        }
        
        return $user;
    }

    /**
     * Set verification state for a brand-new account. Returns the token to
     * email, or null when mail cannot be delivered and the account was
     * auto-verified instead.
     */
    private function applyNewAccountVerification(User $user): ?string
    {
        $user->status = 1;

        if (\App\Support\EmailDeliverability::canSendEmail()) {
            $token = Str::random(64);
            $user->verification_token = $token;
            $user->is_verified = 0;
            $user->email_verified_at = null;
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'verification_sent_at')) {
                $user->verification_sent_at = Carbon::now();
            }

            return $token;
        }

        $user->verification_token = null;
        $user->is_verified = 1;
        $user->email_verified_at = Carbon::now();

        return null;
    }

    /**
     * Rotate the verification token for an unverified account and email a
     * fresh link. Returns true when a link was (re)sent.
     *
     * Besides the per-IP route throttle, the account itself is paced with the
     * standard measures: a cooldown between emails and a daily cap, so a
     * victim's inbox cannot be flooded even from many IPs.
     */
    public function resend_verification(string $email): bool
    {
        $user = User::where('email', $email)->first();

        if (! $user || $user->is_verified || ! \App\Support\EmailDeliverability::canSendEmail()) {
            return false;
        }

        $hasSentAt = \Illuminate\Support\Facades\Schema::hasColumn('users', 'verification_sent_at');

        if ($hasSentAt && $user->verification_sent_at
            && Carbon::parse($user->verification_sent_at)
                ->addSeconds(self::VERIFICATION_RESEND_COOLDOWN_SECONDS)->isFuture()) {
            return false;
        }

        try {
            $dailyKey = 'verify-resend-count:'.sha1(strtolower($email));
            $sentToday = (int) \Illuminate\Support\Facades\Cache::get($dailyKey, 0);
            if ($sentToday >= self::VERIFICATION_RESEND_MAX_PER_DAY) {
                return false;
            }
            \Illuminate\Support\Facades\Cache::put($dailyKey, $sentToday + 1, Carbon::now()->addDay());
        } catch (\Throwable $e) {
            \Log::warning('Verification resend daily-cap check unavailable: '.$e->getMessage());
        }

        $token = Str::random(64);
        $user->verification_token = $token;
        if ($hasSentAt) {
            $user->verification_sent_at = Carbon::now();
        }
        $user->save();

        $request = new Request();
        $request->merge(['email' => $user->email]);
        $this->send_email($request, $token);

        return true;
    }

    public function send_email($request, $token){
        $email = is_string($request->email ?? null) ? $request->email : null;
        $locale = resolve_mail_locale($email);

        $mail['subject'] = with_mail_locale($locale, static function () {
            return __('emails.verify_subject');
        });
        $mail['email'] = $email;
        $mail['body'] = render_mail_view('emails.email_verification', ['token' => $token], $locale, $email);

        SendMailJob::dispatch($mail)->onQueue('default');
    }

    public function save_preferences($user_id,$preferences){

        $preferences = is_array($preferences) ? $preferences : (json_decode($preferences) ?? []);

        foreach($preferences as $subtheme_id){

            $pref = new UserPreference();
            $pref->user_id = $user_id;
            $pref->subtheme_id  = $subtheme_id;
            $pref->save();

        }

    }

    public function save_communities($user_id,$communities){

        $communities = is_array($communities) ? $communities : (json_decode($communities) ?? []);

        foreach($communities as $community_id){

            $comm = new CommunityOfPracticeMembers();
            $comm->user_id = $user_id;
            $comm->community_of_practice_id  = $community_id;
            $comm->save();

        }

    }

    public function user_by_token($token){

        return User::where('verification_token',$token)->first();
    }

    public function verify_account($request){

        $user = $this->user_by_token($request->t);

        if(!$user)
            return null;

        // Links expire after the standard window; the login page offers a resend.
        if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'verification_sent_at')
            && $user->verification_sent_at
            && Carbon::parse($user->verification_sent_at)->addHours(self::VERIFICATION_LINK_TTL_HOURS)->isPast()) {
            return null;
        }

        $user->is_verified = 1;
        $user->status = 1; // Activate the account
        $user->verification_token = null; // Clear the token
        $user->email_verified_at = Carbon::now();
        return $user->update();
    }

    public function update_profile(Request $request){
        return $this->save($request);
    }

    public function update_password(Request $request){

        $user = User::find(current_user()->id);
        $newpass = Hash::make($request->password);
        $user->password = $newpass;
        $user->is_changed = 1;

        return $user->update();
    }

    public function logout(User $user)
    {
        // Revoke all tokens for the user
        $user->tokens->each(function ($token) {
            $token->revoke();
        });

        // Clear the FCM token
        $user->fcm_token = null;
        $user->save();

        return true;
    }

    public function find_by_email($email,$as_social=false){
       
        $qry = User::where('email',$email);
        
        if($as_social):
            $qry->where('is_social_login',true);
        else:
            $qry->where('is_social_login',false);
        endif;

        $user = $qry->first();
        return $user;
    }


  


}
