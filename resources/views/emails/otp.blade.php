<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>OTP Code</title>
</head>
<body>
    <p>Hello{{ $name ? ' ' . $name : '' }},</p>
    <p>Your Mazad World verification code is:</p>
    <h2>{{ $otp }}</h2>
    <p>This code expires in 10 minutes. If you did not request it, please ignore this email.</p>
</body>
</html>
