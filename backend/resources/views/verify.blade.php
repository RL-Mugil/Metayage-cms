<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Verify document — {{ $company }}</title>
<style>
  :root { color-scheme: light; }
  body { margin: 0; min-height: 100vh; display: grid; place-items: center; background: linear-gradient(160deg, #f8fafc, #eef2ff); font-family: Inter, system-ui, -apple-system, Segoe UI, sans-serif; color: #0f172a; }
  .card { width: 100%; max-width: 460px; background: #fff; border: 1px solid #e2e8f0; border-radius: 18px; box-shadow: 0 20px 45px -20px rgba(15, 23, 42, .25); overflow: hidden; margin: 16px; }
  .head { padding: 22px 24px 14px; text-align: center; border-bottom: 1px solid #f1f5f9; }
  .head img { height: 40px; }
  .status { margin: 18px 24px 6px; padding: 14px 16px; border-radius: 12px; font-weight: 600; display: flex; gap: 10px; align-items: center; }
  .ok { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
  .bad { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
  dl { margin: 10px 24px 14px; display: grid; grid-template-columns: 110px 1fr; gap: 8px 12px; font-size: 14px; }
  dt { color: #64748b; }
  dd { margin: 0; font-weight: 500; overflow-wrap: anywhere; }
  .check { margin: 0 24px 18px; padding: 14px 16px; border: 1px dashed #cbd5e1; border-radius: 12px; font-size: 13px; color: #475569; }
  .check b { color: #0f172a; }
  .check input { margin-top: 8px; font-size: 13px; max-width: 100%; }
  #fileResult { margin-top: 10px; font-weight: 600; display: none; }
  .foot { font-size: 12px; color: #64748b; text-align: center; padding: 12px 24px 18px; border-top: 1px solid #f1f5f9; }
</style>
</head>
<body>
  <div class="card">
    <div class="head">
      @if ($logo)<img src="{{ $logo }}" alt="{{ $company }}">@endif
      <div style="margin-top:6px;font-size:13px;color:#64748b">Document verification</div>
    </div>
    @if (! $result)
      <div class="status bad">✕ No signed document has this code.</div>
    @else
      <div class="status {{ $result['valid'] ? 'ok' : 'bad' }}">
        {{ $result['valid'] ? '✓ Genuine — the record of this '.strtolower($result['kind']).' is signed and unchanged.' : '✕ Not valid — this '.strtolower($result['kind']).' was changed after it was signed.' }}
      </div>
      <dl>
        <dt>Document</dt><dd>{{ $result['kind'] }}</dd>
        <dt>Issued by</dt><dd>{{ $company }}</dd>
        <dt>Signed on</dt><dd>{{ $result['signed_at'] }}</dd>
        <dt>Code</dt><dd style="font-family:ui-monospace,monospace">{{ $code }}</dd>
      </dl>
      @if ($result['valid'])
      <div class="check">
        <b>Check your copy.</b> The code above proves our record is genuine. To confirm the file you hold is exactly the one we issued, choose it here.
        It is checked inside your browser and is never uploaded.
        <input type="file" id="fileInput" accept=".pdf,.xlsx,.csv,application/pdf">
        <div id="fileResult" role="status"></div>
      </div>
      @endif
    @endif
    <div class="foot">{{ $company }} · {{ $web }}<br>Internal digital signature of the issuing company (not an Indian DSC). A printed copy can only be checked by its code.</div>
  </div>
@if ($result && $result['valid'])
<script>
(function () {
  var input = document.getElementById('fileInput'), out = document.getElementById('fileResult');
  if (!input || !window.crypto || !crypto.subtle) { if (input) input.disabled = true; return; }
  function show(ok, text) { out.style.display = 'block'; out.style.color = ok ? '#047857' : '#b91c1c'; out.textContent = text; }
  input.addEventListener('change', function () {
    var f = input.files && input.files[0]; if (!f) return;
    out.style.display = 'none';
    var reader = new FileReader();
    reader.onload = function () {
      crypto.subtle.digest('SHA-256', reader.result).then(function (buf) {
        var hex = Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
        return fetch('/verify/{{ $code }}/file', {
          method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify({ sha256: hex })
        });
      }).then(function (r) { return r.json(); }).then(function (j) {
        show(j.match, j.match ? '✓ This file is exactly a copy issued by us.' : '✕ This file does not match any copy we issued. It was changed, re-saved or printed, or it is not ours.');
      }).catch(function () { show(false, 'Could not check the file. Please try again.'); });
    };
    reader.readAsArrayBuffer(f);
  });
})();
</script>
@endif
</body>
</html>
