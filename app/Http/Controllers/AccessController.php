<?php

namespace App\Http\Controllers;

use App\Inventory;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Hash, Mail, Password, URL};
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccessController extends Controller
{
    public function loginPage()
    {
        return view('access', ['mode' => 'login']);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['username' => 'required|string|max:80', 'password' => 'required|string|max:200']);
        if (! Auth::attempt($data + ['active' => true])) {
            return back()->withErrors(['username' => 'Check your credentials or contact your administrator.'])->onlyInput('username');
        }
        $request->session()->regenerate();
        Inventory::audit('login', 'users', auth()->id());

        return redirect()->intended('/');
    }

    public function logout(Request $request)
    {
        Inventory::audit('logout', 'users', auth()->id());

        return $this->signOut($request);
    }

    private function signOut(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function forgot()
    {
        return view('access', ['mode' => 'forgot']);
    }

    public function sendReset(Request $request)
    {
        $data = $request->validate(['email' => 'required|email']);
        Password::sendResetLink($data + ['active' => true]);

        return back()->with('status', 'If the address belongs to an active account, a reset link will be sent.');
    }

    public function resetPage(Request $request, string $token)
    {
        return view('access', ['mode' => 'reset', 'token' => $token, 'email' => $request->query('email')]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string', 'email' => 'required|email',
            'password' => 'required|string|confirmed|min:10|max:72',
        ]);
        $status = Password::reset($data + ['active' => true], function ($user, $password) {
            $user->forceFill(['password' => Hash::make($password), 'remember_token' => Str::random(60)])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            event(new PasswordReset($user));
            Inventory::audit('password_reset', 'users', $user->id);
        });

        return $status === Password::PASSWORD_RESET
            ? redirect('/login')->with('status', __($status))
            : back()->withErrors(['email' => __($status)]);
    }

    public function account(Request $request)
    {
        return view('account', ['record' => $request->user()]);
    }

    public function deactivate(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|string']);
        $user = $request->user();

        DB::transaction(function () use ($user, $data) {
            $activeAdministrators = DB::table('users')->where('role', 'admin')->where('active', true)
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $account = DB::table('users')->lockForUpdate()->find($user->id);
            abort_unless($account && $account->active, 403);

            if (! Hash::check($data['current_password'], $account->password)) {
                throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
            }
            if ($account->role === 'admin' && $activeAdministrators->count() === 1) {
                throw ValidationException::withMessages([
                    'current_password' => 'The last active administrator cannot deactivate their account.',
                ]);
            }

            DB::table('users')->where('id', $user->id)->update([
                'active' => false, 'remember_token' => null, 'updated_at' => now(),
            ]);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            Inventory::audit('account_deactivated', 'users', $user->id);
        }, 3);

        $user->setRememberToken(null);

        return $this->signOut($request)->with('status', 'Your account has been deactivated.');
    }

    public static function profileRules(): array
    {
        return [
            'name' => 'required|string|max:120', 'birthday' => 'nullable|date_format:Y-m-d|before_or_equal:'.Inventory::today(),
            'sex' => 'nullable|string|max:40', 'phone' => 'nullable|string|max:40',
            'street' => 'nullable|string|max:160', 'city' => 'nullable|string|max:100',
            'province' => 'nullable|string|max:100', 'postal_code' => 'nullable|string|max:16',
        ];
    }

    public function profile(Request $request)
    {
        $request->user()->forceFill($request->validate(self::profileRules()))->save();
        Inventory::audit('profile_updated', 'users', auth()->id());

        return back()->with('status', 'Profile saved.');
    }

    public function password(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|string|current_password', 'password' => 'required|string|confirmed|min:10|max:72']);
        $request->user()->forceFill(['password' => Hash::make($data['password']), 'remember_token' => Str::random(60)])->save();
        DB::table('sessions')->where('user_id', auth()->id())->where('id', '!=', $request->session()->getId())->delete();
        $request->session()->regenerate();
        Inventory::audit('password_changed', 'users', auth()->id());

        return back()->with('status', 'Password changed.');
    }

    public function requestEmail(Request $request)
    {
        $data = $request->validate(['new_email' => ['required', 'email', 'max:255', new \App\CaseInsensitiveUnique('users','email')]]);
        $url = URL::temporarySignedRoute('account.email.verify', now()->addMinutes(30), [
            'user' => auth()->id(), 'email' => $data['new_email'], 'version' => hash('sha256', $request->user()->email),
        ]);
        Mail::raw("Confirm your Davao MedCare email change within 30 minutes.\n\n".$url, function ($message) use ($data) {
            $message->to($data['new_email'])->subject('Confirm your Davao MedCare email');
        });

        return back()->with('status', 'A verification link was sent to the new address.');
    }

    public function verifyEmail(Request $request)
    {
        abort_unless((int) $request->query('user') === auth()->id()
            && hash_equals(hash('sha256', $request->user()->email), (string) $request->query('version')), 403);
        $data = $request->validate(['email' => ['required', 'email', 'max:255', new \App\CaseInsensitiveUnique('users','email')]]);
        $request->user()->forceFill(['email' => $data['email'], 'email_verified_at' => now()])->save();
        Inventory::audit('email_changed', 'users', auth()->id());

        return redirect('/account')->with('status', 'Email verified and updated.');
    }
}
