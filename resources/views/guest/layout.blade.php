<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title') - Solen Energy</title>
    <link rel="icon" type="image/png" href="{{ asset('website/images/favicon_big.png') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/icofont.min.css') }}">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif; background: #F7F4F1; color: #2B1A10; font-size: 15px; line-height: 1.5; }
        a { color: #A0582A; }
        .g-top { background: #fff; border-bottom: 1px solid #EADFD6; padding: 14px 20px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
        .g-top img { height: 38px; }
        .g-badge { font-size: 12px; font-weight: 700; color: #7A3410; background: #FDE7D3; border-radius: 999px; padding: 3px 10px; }
        .g-wrap { max-width: 1100px; margin: 0 auto; padding: 20px; }
        .g-head h1 { margin: 0 0 4px; font-size: 24px; }
        .g-head .g-meta { color: #6B5446; font-size: 14px; }
        .g-chip { display: inline-block; background: #F1F1F1; border-radius: 999px; padding: 1px 10px; font-weight: 700; font-size: 13px; margin-left: 6px; }
        .g-nav { display: flex; flex-wrap: wrap; gap: 8px; margin: 18px 0; }
        .g-nav a { text-decoration: none; background: #fff; border: 1px solid #EADFD6; border-radius: 999px; padding: 5px 14px; font-weight: 600; font-size: 14px; color: #3B1A08; }
        .g-nav a.is-current { background: #A0582A; border-color: #A0582A; color: #fff; }
        .g-section { background: #fff; border: 1px solid #EADFD6; border-radius: 14px; padding: 18px 20px; margin-bottom: 18px; scroll-margin-top: 12px; }
        .g-section h2 { margin: 0 0 14px; font-size: 19px; display: flex; align-items: center; gap: 8px; }
        .g-section h3 { margin: 18px 0 8px; font-size: 15px; text-transform: uppercase; letter-spacing: .04em; color: #6B5446; }
        .g-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px 18px; }
        .g-field small { display: block; color: #8A7465; font-size: 12px; font-weight: 600; }
        .g-field div { font-weight: 600; word-break: break-word; }
        .g-note { border-left: 3px solid #F2C9A7; padding: 6px 12px; margin-bottom: 10px; }
        .g-note .g-note-meta { font-size: 12px; color: #8A7465; margin-bottom: 2px; }
        .g-note .g-note-text { white-space: pre-wrap; word-break: break-word; }
        .g-files { list-style: none; padding: 0; margin: 0; }
        .g-files li { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 0; border-bottom: 1px solid #F3ECE6; }
        .g-files li:last-child { border-bottom: 0; }
        .g-files a { font-weight: 600; text-decoration: none; word-break: break-word; }
        .g-files span { color: #8A7465; font-size: 12px; white-space: nowrap; }
        .g-empty { color: #8A7465; font-style: italic; }
        .g-foot { text-align: center; color: #8A7465; font-size: 12px; padding: 10px 0 30px; }
    </style>
</head>
<body>
    <div class="g-top">
        <img src="{{ asset('assets/images/logo.png') }}" alt="Solen Energy">
        <span class="g-badge"><i class="icofont-eye-alt"></i> Read-only guest view</span>
    </div>
    <div class="g-wrap">
        @yield('content')
    </div>
</body>
</html>
