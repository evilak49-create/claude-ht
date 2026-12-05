<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>后台账号安全</title>
    <style>
        :root{font-family:system-ui,sans-serif;color:#1b1b1b;background:#f6f6f5}
        main{box-sizing:border-box;max-width:34rem;margin:3rem auto;padding:1.5rem;background:white;border:1px solid #e3e3e0;border-radius:1rem}
        h1{margin-top:0;font-size:1.5rem}label,input{display:block}label{margin:.9rem 0 .3rem;font-weight:600}
        input{box-sizing:border-box;width:100%;border:1px solid #a3a3a0;border-radius:.5rem;padding:.65rem;font:inherit}
        button{padding:.7rem 1rem;border:0;border-radius:.5rem;font:inherit;font-weight:600;cursor:pointer}
        .save{margin-top:1rem;background:#fbbf24;color:#18181b}.error{color:#991b1b}
        img{display:block;width:11rem;height:11rem}code{overflow-wrap:anywhere;user-select:all}
        form+form{margin-top:1rem}@media(max-width:36rem){main{margin:1rem}}
    </style>
</head>
<body>
<main>
    <h1>后台账号安全</h1>
    @if ($secret)
        <p>在 Google Authenticator 扫描二维码，或手动输入设置密钥，再填写当前验证码。</p>
        @if ($image)
            <img src="{{ $image }}" alt="Google Authenticator 设置二维码">
        @endif
        <p>设置密钥 <code>{{ $secret }}</code></p>
    @endif
    @if ($errors->any())
        <ul class="error" role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    <form method="post" action="{{ route('admin.security.update') }}">
        @csrf
        <label for="current-password">当前密码</label>
        <input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
        @if ($admin->must_change_password || !$secret)
            <label for="password">新密码</label>
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
            <label for="password-confirmation">确认新密码</label>
            <input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
        @endif
        <label for="code">六位验证码</label>
        <input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code" maxlength="6" required>
        <button class="save">保存安全设置</button>
    </form>
    @if ($admin->needsSecuritySetup())
        <form method="post" action="{{ route('filament.admin.auth.logout') }}">
            @csrf
            <button>退出登录</button>
        </form>
    @else
        <p><a href="{{ url('/admin') }}">返回后台</a></p>
    @endif
</main>
</body>
</html>
