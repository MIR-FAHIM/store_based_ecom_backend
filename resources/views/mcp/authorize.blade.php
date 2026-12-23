<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>MyZoo Merchant – Claude</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px 16px;background:#f3f5f4;color:#17211c;font:16px/1.5 system-ui,-apple-system,"Segoe UI","Noto Sans Bengali",sans-serif}
main{width:100%;max-width:420px;background:#fff;border:1px solid #dfe5e1;border-radius:14px;padding:26px 22px}
h1{font-size:21px;line-height:1.35;margin:0 0 6px}
p{margin:0 0 14px}.muted{color:#56635c;font-size:14px}
ul{margin:0 0 18px;padding-left:20px;font-size:15px}li{margin-bottom:4px}
label{display:block;font-weight:600;font-size:14px;margin:0 0 5px}
input[type=text],input[type=password]{width:100%;font:inherit;padding:11px 12px;border:1px solid #aebab3;border-radius:9px;margin-bottom:14px}
input:focus,button:focus-visible{outline:3px solid #9ad9bb;outline-offset:1px}
button{width:100%;font:inherit;font-weight:700;padding:12px;border-radius:9px;border:0;cursor:pointer}
.go{background:#0b6b43;color:#fff}.no{background:none;color:#56635c;margin-top:6px}
.error{background:#fdecea;color:#8c1d14;border-radius:9px;padding:10px 12px;font-size:14px}
</style>
</head>
<body>
<main>
@if ($invalid)
    <h1>সংযোগ করা যাচ্ছে না</h1>
    <p>এই লিংকটি সঠিক নয়। Claude থেকে আবার Connect চাপুন।</p>
    <p class="muted">This link is not valid. Press Connect in Claude again.</p>
@else
    <h1>আপনার দোকান Claude-এর সাথে যুক্ত করুন</h1>
    <p class="muted">Connect your MyZoo shop to Claude{{ $isLoopback ? ' Code on this computer' : '' }}</p>
    <p>অনুমতি দিলে Claude দেখতে পারবে:</p>
    <ul>
        <li>অর্ডার ও কাস্টমারের নাম, ফোন, ঠিকানা</li>
        <li>বিক্রি ও ক্যাশের হিসাব, বাকির তালিকা</li>
        <li>পণ্যের দাম ও স্টক</li>
    </ul>
    <p class="muted">Claude শুধু দেখতে পারবে, কিছু পরিবর্তন করতে পারবে না। It can read your orders, customers, sales, dues and products, but cannot change anything.</p>
    @if ($error)<p class="error" role="alert">{{ $error }}</p>@endif
    <form method="post" action="{{ $action }}">
        @foreach ($fields as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
        <label for="login">মোবাইল নম্বর বা ইমেইল</label>
        <input id="login" type="text" name="login" value="{{ $login }}" autocomplete="username" autocapitalize="none" required>
        <label for="password">পাসওয়ার্ড</label>
        <input id="password" type="password" name="password" autocomplete="current-password" required>
        <button class="go" type="submit" name="action" value="allow">সাইন ইন করে অনুমতি দিন</button>
        <button class="no" type="submit" name="action" value="cancel" formnovalidate>বাতিল</button>
    </form>
@endif
</main>
</body>
</html>
