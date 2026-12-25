# Real-WordPress checks against the Local test site

The harnesses in this directory run under php-wasm with stubs. A few behaviours
only exist in real WordPress (core's `map_meta_cap`, a plugin's own REST
handlers), so they get a real run against
`C:/Users/bmtrn/Local Sites/test-site/app/public` instead.

Start the site's MySQL first (Local's own binary, site id `EnTcRDbV6`):

```bash
"/c/Users/bmtrn/AppData/Roaming/Local/lightning-services/mysql-8.4.0+2/bin/win64/bin/mysqld.exe" \
  --defaults-file="C:/Users/bmtrn/AppData/Roaming/Local/run/EnTcRDbV6/conf/mysql/my.cnf" &
```

Then run a check with the site's PHP. MySQL is not in the default CLI php.ini,
so pass one that loads it (see the `extension_dir` in Local's
`conf/php.ini.hbs`):

```bash
PHP="/c/Users/bmtrn/AppData/Roaming/Local/lightning-services/php-8.2.29+0/bin/win64/php.exe"
INI="C:/Users/bmtrn/.hermes-home/profiles/turing/cache/scratch/local-php-cli.ini"
cd /c/Users/bmtrn/bt-mcp
"$PHP" -c "$INI" phpwasm/real-site-seo-test.php            # Rank Math registered (route path)
"$PHP" -c "$INI" phpwasm/real-site-seo-test.php fallback   # Rank Math unregistered (no route)
```

`real-site-seo-test.php` copies the plugin files it exercises into the site's
`wp-content/plugins/bt-mcp/` first (`cp -r plugin/. <site>/wp-content/plugins/bt-mcp/`),
so the site always runs the working tree. It creates two draft fixture pages
(`bt-mcp-seo-fixture-small`, `bt-mcp-seo-fixture-large`, the latter 77 KB) and
reuses them afterwards.
