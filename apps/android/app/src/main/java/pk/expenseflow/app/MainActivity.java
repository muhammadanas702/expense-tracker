package pk.expenseflow.app;

import android.app.Activity;
import android.app.AlertDialog;
import android.app.DownloadManager;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.IntentFilter;
import android.os.Build;
import android.provider.Settings;
import androidx.core.content.FileProvider;
import android.content.SharedPreferences;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.Manifest;
import android.net.Uri;
import android.os.Bundle;
import android.net.ConnectivityManager;
import android.net.NetworkCapabilities;
import android.os.Environment;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.webkit.SafeBrowsingResponse;
import android.widget.Toast;

import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import org.json.JSONObject;
import org.json.JSONTokener;
import java.net.HttpURLConnection;
import java.net.URL;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;

/** Thin shell: shows https://expenseflow.rf.gd/ full screen, keeps the login, handles uploads, downloads and Back. */
public class MainActivity extends Activity {
    private static final String HOST = "expenseflow.rf.gd";
    private static final String HOME = "https://" + HOST + "/auth/login.php";
    private static final int PICK = 1;
    private WebView web;
    private ValueCallback<Uri[]> pending;
    private boolean showingSnapshot = false;
    private static final String RELEASE_API = "https://api.github.com/repos/muhammadanas702/expense-tracker/releases/latest";

    // ---- "Continue with Google": the browser comes back with expenseflow://auth?h=<id>&p=<proof> ----
    /** The login page address that finishes the Google sign-in, or null when the intent is something else. */
    private String googleReturnUrl(Intent i) {
        try {
            Uri d = i == null ? null : i.getData();
            if (d == null || !"expenseflow".equals(d.getScheme()) || !"auth".equals(d.getHost())) return null;
            String h = d.getQueryParameter("h"), p = d.getQueryParameter("p");
            if (h == null || p == null || !h.matches("[0-9a-f]{32}") || !p.matches("[0-9a-f]{48}")) return null;
            return HOME + "?gh=" + h + "&gp=" + p;
        } catch (Exception e) { return null; }
    }

    /** Text shared to the app from another app (Share > ExpenseFlow): opens Quick add with the text filled in. */
    private String shareUrl(Intent i) {
        try {
            if (i == null || !Intent.ACTION_SEND.equals(i.getAction()) || !"text/plain".equals(i.getType())) return null;
            CharSequence t = i.getCharSequenceExtra(Intent.EXTRA_TEXT);
            if (t == null) return null;
            String s = t.toString().trim();
            if (s.isEmpty()) return null;
            if (s.length() > 600) s = s.substring(0, 600);
            return "https://" + HOST + "/quick-add.php?sms=" + java.net.URLEncoder.encode(s, "UTF-8");
        } catch (Exception e) { return null; }
    }

    /** A tapped alert: opens that page of the site (the path was checked when the notification was made). */
    private String alertUrl(Intent i) {
        try {
            String p = i == null ? null : i.getStringExtra("open_path");
            if (p == null || p.isEmpty() || p.startsWith("/") || p.contains(":") || p.contains("..")) return null;
            return "https://" + HOST + "/" + p;
        } catch (Exception e) { return null; }
    }

    @Override
    protected void onNewIntent(Intent i) {
        super.onNewIntent(i);
        setIntent(i);
        String back = googleReturnUrl(i);
        if (back == null) back = shareUrl(i);
        if (back == null) back = alertUrl(i);
        if (back != null && web != null) web.loadUrl(back);
    }

    // ---- Update check: asks GitHub for the newest release and offers the download when it is newer ----
    private String myVersion() {
        try { return getPackageManager().getPackageInfo(getPackageName(), 0).versionName; } catch (Exception e) { return "1.0.0"; }
    }
    /** False in the Lite build, which declares no SMS permission (so Play Protect lets it install). */
    private boolean declaresSms() {
        try {
            String[] r = getPackageManager().getPackageInfo(getPackageName(), PackageManager.GET_PERMISSIONS).requestedPermissions;
            if (r != null) for (String p : r) if (Manifest.permission.READ_SMS.equals(p)) return true;
        } catch (Exception ignored) { }
        return false;
    }
    private static int[] parts(String v) {
        String[] p = v.replaceAll("[^0-9.]", "").split("\\.");
        int[] r = new int[3];
        for (int i = 0; i < 3 && i < p.length; i++) { try { r[i] = Integer.parseInt(p[i]); } catch (Exception ignored) { } }
        return r;
    }
    private static boolean newer(String latest, String mine) {
        int[] a = parts(latest), b = parts(mine);
        for (int i = 0; i < 3; i++) { if (a[i] != b[i]) return a[i] > b[i]; }
        return false;
    }
    // ---- Update inside the app: download the APK, then hand it to Android's installer (one tap to confirm) ----
    private File updateFile;
    private boolean waitingForPermission = false;
    private BroadcastReceiver doneReceiver;

    private void downloadUpdate(String url) {
        try {
            updateFile = new File(getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS), "ExpenseFlow-update.apk");
            if (updateFile.exists()) updateFile.delete();
            DownloadManager dm = (DownloadManager) getSystemService(DOWNLOAD_SERVICE);
            DownloadManager.Request q = new DownloadManager.Request(Uri.parse(url));
            q.setTitle("ExpenseFlow update");
            q.setMimeType("application/vnd.android.package-archive");
            q.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            q.setDestinationUri(Uri.fromFile(updateFile));
            final long id = dm.enqueue(q);
            doneReceiver = new BroadcastReceiver() {
                @Override public void onReceive(Context c, Intent i) {
                    if (i.getLongExtra(DownloadManager.EXTRA_DOWNLOAD_ID, -1) != id) return;
                    try { unregisterReceiver(this); } catch (Exception ignored) { }
                    doneReceiver = null;
                    installUpdate();
                }
            };
            IntentFilter f = new IntentFilter(DownloadManager.ACTION_DOWNLOAD_COMPLETE);
            if (Build.VERSION.SDK_INT >= 33) registerReceiver(doneReceiver, f, Context.RECEIVER_EXPORTED); else registerReceiver(doneReceiver, f);
            Toast.makeText(this, "Downloading the update… you will be asked to install it when it finishes.", Toast.LENGTH_LONG).show();
        } catch (Exception e) {
            Toast.makeText(this, "Could not start the download.", Toast.LENGTH_LONG).show();
        }
    }

    private void installUpdate() {
        if (updateFile == null || !updateFile.exists()) { Toast.makeText(this, "The update file is missing. Try again.", Toast.LENGTH_LONG).show(); return; }
        if (Build.VERSION.SDK_INT >= 26 && !getPackageManager().canRequestPackageInstalls()) {
            // First time only: Android asks the user to allow ExpenseFlow to install updates.
            waitingForPermission = true;
            Toast.makeText(this, "Allow ExpenseFlow to install updates, then press Back.", Toast.LENGTH_LONG).show();
            startActivity(new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:" + getPackageName())));
            return;
        }
        try {
            Uri apk = FileProvider.getUriForFile(this, "pk.expenseflow.app.files", updateFile);
            Intent i = new Intent(Intent.ACTION_VIEW);
            i.setDataAndType(apk, "application/vnd.android.package-archive");
            i.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_ACTIVITY_NEW_TASK);
            startActivity(i);
        } catch (Exception e) {
            Toast.makeText(this, "Could not open the installer.", Toast.LENGTH_LONG).show();
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        AlertPoller.schedule(this);
        AlertPoller.pollNow(this, false); // opening the app always fetches waiting alerts, even when the phone paused the background job
        if (waitingForPermission && Build.VERSION.SDK_INT >= 26 && getPackageManager().canRequestPackageInstalls()) {
            waitingForPermission = false;
            installUpdate();
        }
    }

    /** Small bridge so the Profile page can show the version and run "Check for updates". */
    private class Bridge {
        @JavascriptInterface public String version() { return myVersion(); }
        @JavascriptInterface public void checkUpdate() { runOnUiThread(() -> checkForUpdate(true)); }

        // ---- Quick add: "Read my messages" (asks Android for the SMS permission; the page shows only money messages) ----
        @JavascriptInterface public boolean smsSupported() { return declaresSms(); }
        @JavascriptInterface public boolean smsGranted() { return checkSelfPermission(Manifest.permission.READ_SMS) == PackageManager.PERMISSION_GRANTED; }
        @JavascriptInterface public void smsAsk() {
            runOnUiThread(() -> {
                if (Build.VERSION.SDK_INT >= 33) requestPermissions(new String[]{Manifest.permission.READ_SMS, Manifest.permission.RECEIVE_SMS, Manifest.permission.POST_NOTIFICATIONS}, SMS_REQ);
                else if (Build.VERSION.SDK_INT >= 23) requestPermissions(new String[]{Manifest.permission.READ_SMS, Manifest.permission.RECEIVE_SMS}, SMS_REQ);
            });
        }
        /** Opens this app's page in Android settings (used when the person denied the permission "for good"). */
        @JavascriptInterface public void smsSettings() {
            runOnUiThread(() -> {
                try { startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + getPackageName()))); } catch (Exception ignored) { }
            });
        }
        // ---- Background auto-add (Part 48d): the page hands the phone a secret; SmsReceiver uses it when a message arrives ----
        @JavascriptInterface public boolean smsBackgroundReady() { return checkSelfPermission(Manifest.permission.RECEIVE_SMS) == PackageManager.PERMISSION_GRANTED && checkSelfPermission(Manifest.permission.READ_SMS) == PackageManager.PERMISSION_GRANTED; }
        @JavascriptInterface public boolean smsHasToken() { return SmsSync.hasToken(MainActivity.this); }
        @JavascriptInterface public void smsSetToken(String token, String base) {
            if (token != null && token.matches("[0-9a-f]{64}") && ("https://" + HOST).equals(base)) SmsSync.saveToken(MainActivity.this, token, base);
        }
        @JavascriptInterface public void smsClearToken() { SmsSync.clearToken(MainActivity.this); }
        /** JSON array [{id, from, date, text}] of the newest money messages of the last {days} days (max 40); "[]" without permission. */
        /** JSON counts for the "Check my SMS setup" panel (see SmsSync.probe). */
        @JavascriptInterface public String smsProbe(int days, double sinceMs) { return SmsSync.probe(MainActivity.this, Math.max(1, Math.min(days, 90)), (long) sinceMs).toString(); }
        // ---- Alerts (Part 130b): the page registers this phone and asks for the notification permission ----
        @JavascriptInterface public boolean alertsSupported() { return true; }
        @JavascriptInterface public boolean alertsHasToken() { return AlertPoller.hasToken(MainActivity.this); }
        @JavascriptInterface public void alertsSetToken(String token, String base) {
            if (token != null && token.matches("[0-9a-f]{64}") && base != null && (("https://" + HOST).equals(base) || "https://expenseflow.page".equals(base))) AlertPoller.saveToken(MainActivity.this, token, base);
        }
        @JavascriptInterface public void alertsCheckNow() { AlertPoller.pollNow(MainActivity.this, true); }
        @JavascriptInterface public void alertsClearToken() { AlertPoller.clearToken(MainActivity.this); }
        @JavascriptInterface public boolean alertsNotifGranted() { return Build.VERSION.SDK_INT < 33 || checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED; }
        @JavascriptInterface public void alertsAsk() {
            runOnUiThread(() -> { if (Build.VERSION.SDK_INT >= 33) requestPermissions(new String[]{Manifest.permission.POST_NOTIFICATIONS}, ALERT_REQ); });
        }
        @JavascriptInterface public boolean smsNotifGranted() { return Build.VERSION.SDK_INT < 33 || checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED; }
        @JavascriptInterface public String smsRead(int days) { return readMoneySms(Math.max(1, Math.min(days, 90))); }
    }

    private static final int SMS_REQ = 2;
    private static final int ALERT_REQ = 3;
    /** Reads the inbox on the phone and keeps only messages that look like a payment (see SmsSync). Nothing is sent anywhere. */
    private String readMoneySms(int days) { return SmsSync.readMoneySms(this, days).toString(); }

    @Override
    public void onRequestPermissionsResult(int req, String[] perms, int[] results) {
        super.onRequestPermissionsResult(req, perms, results);
        if (req != SMS_REQ || web == null) return;
        boolean ok = results.length > 0 && results[0] == PackageManager.PERMISSION_GRANTED;
        web.evaluateJavascript("window.efSmsPermission&&window.efSmsPermission(" + ok + ")", null);
    }
    private void note(String m) { runOnUiThread(() -> Toast.makeText(this, m, Toast.LENGTH_LONG).show()); }
    private void checkForUpdate() { checkForUpdate(false); }
    private void checkForUpdate(boolean manual) {
        if (manual) Toast.makeText(this, "Checking for updates…", Toast.LENGTH_SHORT).show();
        new Thread(() -> {
            try {
                HttpURLConnection c = (HttpURLConnection) new URL(RELEASE_API).openConnection();
                c.setConnectTimeout(6000); c.setReadTimeout(6000);
                c.setRequestProperty("Accept", "application/vnd.github+json");
                if (c.getResponseCode() != 200) { if (manual) note("Could not check right now. Try again later."); return; }
                ByteArrayOutputStream out = new ByteArrayOutputStream();
                try (InputStream in = c.getInputStream()) { byte[] buf = new byte[4096]; int n; while ((n = in.read(buf)) > 0) out.write(buf, 0, n); }
                JSONObject j = new JSONObject(out.toString("UTF-8"));
                String tag = j.getString("tag_name");
                String apk = null;
                org.json.JSONArray assets = j.getJSONArray("assets");
                for (int i = 0; i < assets.length(); i++) {
                    JSONObject a = assets.getJSONObject(i);
                    String an = a.getString("name");
                    // Lite and full installs update with their own file (the full one would be blocked by Play Protect on a Lite phone).
                    if (an.endsWith(".apk") && an.toLowerCase().contains("lite") == !declaresSms()) { apk = a.getString("browser_download_url"); break; }
                }
                if (apk == null || !newer(tag, myVersion())) { if (manual) note("You have the latest version (" + myVersion() + ")."); return; }
                SharedPreferences sp = getSharedPreferences("update", MODE_PRIVATE);
                if (!manual && tag.equals(sp.getString("later_tag", "")) && System.currentTimeMillis() - sp.getLong("later_at", 0) < 24L * 3600 * 1000) return;
                final String url = apk, ver = tag;
                runOnUiThread(() -> {
                    if (isFinishing()) return;
                    new AlertDialog.Builder(this)
                        .setTitle("Update available")
                        .setMessage("A new version of ExpenseFlow (" + ver + ") is ready. You have " + myVersion() + ".\n\nThe update downloads here and Android then asks you to confirm the install. Your data stays.")
                        .setPositiveButton("Update now", (d, w) -> downloadUpdate(url))
                        .setNegativeButton("Later", (d, w) -> sp.edit().putString("later_tag", ver).putLong("later_at", System.currentTimeMillis()).apply())
                        .show();
                });
            } catch (Exception ignored) { if (manual) note("No internet connection."); }
        }).start();
    }

    // ---- Saved pages: a copy of each page you open is kept on the phone and shown when there is no internet ----
    private File snapFile(String url) {
        try {
            String key = url.replaceAll("#.*$", "");
            byte[] d = MessageDigest.getInstance("SHA-1").digest(key.getBytes(StandardCharsets.UTF_8));
            StringBuilder sb = new StringBuilder();
            for (byte x : d) sb.append(String.format("%02x", x));
            File dir = new File(getFilesDir(), "snap");
            if (!dir.exists()) dir.mkdirs();
            return new File(dir, sb + ".html");
        } catch (Exception e) { return null; }
    }
    private void clearSnapshots() {
        File[] f = new File(getFilesDir(), "snap").listFiles();
        if (f != null) for (File x : f) x.delete();
    }
    private void saveSnapshot(String url) {
        web.evaluateJavascript("(function(){return document.documentElement.outerHTML})()", v -> {
            try {
                if (v == null || v.length() < 200) return;
                String html = (String) new JSONTokener(v).nextValue();
                File f = snapFile(url);
                if (f == null) return;
                try (FileOutputStream o = new FileOutputStream(f)) { o.write(("<!DOCTYPE html>" + html).getBytes(StandardCharsets.UTF_8)); }
            } catch (Exception ignored) { }
        });
    }
    private String readSnapshot(String url) {
        try {
            File f = snapFile(url);
            if (f == null || !f.exists()) return null;
            byte[] b = new byte[(int) f.length()];
            try (FileInputStream i = new FileInputStream(f)) { i.read(b); }
            return new String(b, StandardCharsets.UTF_8);
        } catch (Exception e) { return null; }
    }
    private boolean online() {
        try {
            ConnectivityManager cm = (ConnectivityManager) getSystemService(CONNECTIVITY_SERVICE);
            NetworkCapabilities c = cm.getNetworkCapabilities(cm.getActiveNetwork());
            return c != null && c.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET);
        } catch (Exception e) { return true; }
    }
    /** Show the saved copy of this page (or of the dashboard when the login page is asked for). */
    private boolean showSaved(String url) {
        String html = readSnapshot(url);
        String base = url;
        if (html == null && url.contains("/auth/login.php")) {
            base = HOME.replace("auth/login.php", "dashboard.php");
            html = readSnapshot(base);
        }
        if (html == null) return false;
        showingSnapshot = true;
        web.loadDataWithBaseURL(base, html, "text/html", "UTF-8", base);
        return true;
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        web = new WebView(this);
        setContentView(web);
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setAllowFileAccess(false);
        s.setMediaPlaybackRequiresUserGesture(true);
        s.setUserAgentString(s.getUserAgentString() + " ExpenseFlowApp/" + myVersion());
        web.addJavascriptInterface(new Bridge(), "EFApp");
        CookieManager.getInstance().setAcceptCookie(true);
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, true);

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView v, WebResourceRequest r) {
                Uri u = r.getUrl();
                if (u.getPath() != null && u.getPath().endsWith("/auth/logout.php")) clearSnapshots();
                // Google refuses sign-in inside a web view: its first step goes to the normal browser (the page keeps waiting).
                if (HOST.equals(u.getHost()) && u.getPath() != null && u.getPath().endsWith("/auth/google.php")) {
                    try { startActivity(new Intent(Intent.ACTION_VIEW, u)); } catch (Exception ignored) { }
                    return true;
                }
                if (HOST.equals(u.getHost()) || "file".equals(u.getScheme())) return false;
                try { startActivity(new Intent(Intent.ACTION_VIEW, u)); } catch (Exception ignored) { }
                return true;
            }
            /**
             * Google's Safe Browsing list sometimes flags free sub-domains like this one by mistake. This app only ever shows our own site
             * (every other address opens in the normal browser), so for OUR host the warning page is skipped; anything else is stopped.
             */
            @Override
            @android.annotation.TargetApi(27)
            public void onSafeBrowsingHit(WebView v, WebResourceRequest r, int threatType, SafeBrowsingResponse cb) {
                if (r != null && r.getUrl() != null && HOST.equals(r.getUrl().getHost())) cb.proceed(false);
                else cb.backToSafety(true);
            }
            @Override
            public void onPageFinished(WebView v, String url) {
                if (showingSnapshot || url == null || !url.contains(HOST)) { showingSnapshot = false; return; }
                if (url.contains("/auth/login.php") || url.contains("/auth/register.php")) { clearSnapshots(); return; }
                if (!url.contains("/auth/") && !url.contains("/admin/") && online()) saveSnapshot(url);
            }
            @Override
            public void onReceivedError(WebView v, WebResourceRequest r, WebResourceError e) {
                if (!r.isForMainFrame()) return;
                if (!showSaved(r.getUrl().toString())) v.loadUrl("file:///android_asset/offline.html");
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public boolean onShowFileChooser(WebView v, ValueCallback<Uri[]> cb, FileChooserParams p) {
                if (pending != null) pending.onReceiveValue(null);
                pending = cb;
                try {
                    startActivityForResult(p.createIntent(), PICK);
                } catch (Exception e) {
                    pending = null;
                    return false;
                }
                return true;
            }
        });
        web.setDownloadListener((url, ua, cd, mime, len) -> {
            try {
                DownloadManager.Request q = new DownloadManager.Request(Uri.parse(url));
                CookieManager.getInstance().flush();
                String ck = CookieManager.getInstance().getCookie(url);
                if (ck != null) q.addRequestHeader("Cookie", ck);
                // Same browser identity as the page, so the host serves the file and not a "checking your browser" page.
                if (ua != null) q.addRequestHeader("User-Agent", ua);
                q.addRequestHeader("Referer", HOME);
                q.addRequestHeader("Accept", "*/*");
                q.setMimeType(mime);
                q.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                q.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, URLUtil.guessFileName(url, cd, mime));
                ((DownloadManager) getSystemService(DOWNLOAD_SERVICE)).enqueue(q);
                Toast.makeText(this, "Downloading…", Toast.LENGTH_SHORT).show();
            } catch (Exception e) {
                startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)));
            }
        });
        String back = googleReturnUrl(getIntent());
        if (back == null) back = shareUrl(getIntent());
        if (back == null) back = alertUrl(getIntent());
        AlertPoller.schedule(this);
        if (back != null) web.loadUrl(back); else if (b != null) web.restoreState(b); else web.loadUrl(HOME);
        checkForUpdate();
        web.setSystemUiVisibility(View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR);
    }

    @Override
    protected void onActivityResult(int req, int res, Intent data) {
        if (req == PICK && pending != null) {
            pending.onReceiveValue(res == RESULT_OK && data != null ? WebChromeClient.FileChooserParams.parseResult(res, data) : null);
            pending = null;
        }
        super.onActivityResult(req, res, data);
    }

    @Override protected void onSaveInstanceState(Bundle b) { super.onSaveInstanceState(b); web.saveState(b); }
    @Override protected void onPause() { super.onPause(); CookieManager.getInstance().flush(); }

    @Override
    public void onBackPressed() {
        if (web.canGoBack()) web.goBack(); else super.onBackPressed();
    }
}
