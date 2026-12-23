<x-guest-layout>
    <div class="mb-4 text-sm text-slate-700">
        {{ __('メールに記載されたリンクを開いて認証を完了してください。登録と同じブラウザーでは認証後に自動ログインします。') }}
    </div>

    @if (session('status') == 'verification-link-requested')
        <div class="mb-4 rounded-xl border border-cyan-300 bg-cyan-50 px-4 py-3 text-sm font-bold text-slate-900">
            {{ __('認証が必要なアカウントであれば、メールを送信しました。すでに登録済みの場合はログインしてください。') }}
        </div>
    @elseif (session('status') == 'verification-link-sent')
        <div class="mb-4 font-medium text-sm text-green-700">
            {{ __('新しい認証リンクを送信しました。') }}
        </div>
    @elseif (session('status') == 'verification-link-send-failed')
        <div class="mb-4 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm font-bold text-black">
            {{ __('確認メールを送信できませんでした。メール認証が完了するまで登録は完了しません。時間をおいて再送信するか、管理者へお問い合わせください。') }}
        </div>
    @endif

    @if ($errors->has('email') || $errors->has('password'))
        <div class="mb-4 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-black">
            {{ $errors->first('email') ?: $errors->first('password') }}
        </div>
    @endif

    <div class="mt-4">
        @if (auth()->check() || $pendingUser)
            <form method="POST" action="{{ route('verification.send') }}">
                @csrf
                <x-primary-button>{{ __('認証メールを再送信') }}</x-primary-button>
            </form>

            @auth
            <form method="POST" action="{{ route('logout') }}" class="mt-4">
                @csrf
                <button type="submit" class="min-h-11 rounded-md text-sm text-blue-800 underline hover:text-blue-900 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
                    {{ __('ログアウト') }}
                </button>
            </form>
            @endauth
        @else
            <p class="mt-4 text-sm text-slate-700">
                {{ __('登録したブラウザーで再送してください。セッションが失われた場合は、登録画面で同じ登録情報を入力して再送してください。認証済みの場合はログインできます。') }}
                <a class="underline" href="{{ route('register') }}">{{ __('登録画面') }}</a>
                <a class="underline" href="{{ route('login') }}">{{ __('ログイン') }}</a>
            </p>
        @endif
    </div>
</x-guest-layout>
