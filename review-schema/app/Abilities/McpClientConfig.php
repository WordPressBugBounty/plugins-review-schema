<?php
/**
 * MCP client setup per app: the configuration and the setup prompt (D23, D23.1, D23.3).
 *
 * @package Rtrs\Abilities
 */

namespace Rtrs\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the MCP Setup page content for each AI app (Claude Code,
 * Claude Desktop, Codex, Cursor, other apps): one connection, the MCP
 * Adapter's default server, signed in with an Authorization header (D23.1,
 * as Elementor's own setup): Claude Code and Cursor connect natively as a
 * remote HTTP server; Claude Desktop, Codex and other apps start mcp-remote
 * (pinned) with the header inline in its args, exactly as Elementor (D23.2). The header is "Basic " + base64(login:password):
 * the generated prompt carries the real value (returned once, never stored;
 * for the four named apps the login and password are only in it, D23.3);
 * the manual configuration and saved setups carry AUTH_PLACEHOLDER. Every
 * value is encoded for its block: JSON-encoded in JSON, a TOML basic string
 * in TOML, single-quoted in the shell command. Plain text only: the page
 * escapes it on output.
 */
class McpClientConfig {

	/**
	 * mcp-remote, pinned (D23.1): 0.16.7 (2026-11-19), the current release;
	 * --header, ${VAR} expansion in header values and --allow-http.
	 */
	const MCP_REMOTE = 'mcp-remote@0.16.7';

	/** The alternative connector (For developers on MCP Docs). */
	const WORDPRESS_REMOTE = '@automattic/mcp-wordpress-remote@0.5.1';

	/** Authorization placeholder in the manual configuration and saved setups. */
	const AUTH_PLACEHOLDER = 'Basic BASE64_OF_USERNAME_COLON_APPLICATION_PASSWORD';

	/** Username placeholder (the alternative connector, the Other tab's details). */
	const USERNAME_PLACEHOLDER = 'YOUR_WP_USERNAME';

	/** Password placeholder (the alternative connector, the Other tab's details, saved prompts). */
	const PASSWORD_PLACEHOLDER = 'YOUR_APPLICATION_PASSWORD';

	/** mcp-remote's README section on headers (the environment-variable form for Windows). */
	const MCP_REMOTE_HEADERS_DOC = 'https://github.com/punkpeye/mcp-remote#custom-headers';

	/**
	 * The apps, in tab order: key => label.
	 *
	 * @return array<string,string>
	 */
	public static function apps() {
		return [
			'claude-code'    => 'Claude Code',
			'claude-desktop' => 'Claude Desktop',
			'codex'          => 'Codex',
			'cursor'         => 'Cursor',
			'other'          => __( 'Other', 'review-schema' ),
		];
	}

	/**
	 * The server name in the app's configuration, e.g. "plugindev-mcp-adapter-default-server" (D18).
	 *
	 * @return string
	 */
	public static function server_key() {
		return McpServer::client_server_key( McpServer::ADAPTER_DEFAULT_SERVER_ID );
	}

	/**
	 * This site's MCP Adapter default server URL.
	 *
	 * @return string
	 */
	public static function server_url() {
		return esc_url_raw( rest_url( 'mcp/mcp-adapter-default-server' ) );
	}

	/**
	 * Whether the server URL is plain http:// (mcp-remote then needs --allow-http).
	 *
	 * @return bool
	 */
	public static function is_http() {
		return 'http' === wp_parse_url( self::server_url(), PHP_URL_SCHEME );
	}

	/**
	 * The Authorization header value: "Basic " + base64(login:password).
	 * The base64 part cannot hold a line break, quote or space, so nothing
	 * in the login or password can break out of a header, JSON, TOML or
	 * shell value (the one space is the fixed one after "Basic"). A login with ":" can't be sent this way (null).
	 *
	 * @param string $username Login.
	 * @param string $password Application password.
	 * @return string|null
	 */
	public static function auth_header( $username, $password ) {
		$username = (string) $username;
		if ( '' === $username || false !== strpos( $username, ':' ) || preg_match( '/[\p{Cc}]/u', $username . $password ) ) {
			return null;
		}

		return 'Basic ' . base64_encode( $username . ':' . $password ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic authentication.
	}

	/**
	 * The app's name in sentences ("Claude Code", or "your app").
	 *
	 * @param string $app App key.
	 * @return string
	 */
	public static function app_name( $app ) {
		return 'other' === $app ? __( 'your app', 'review-schema' ) : ( self::apps()[ $app ] ?? __( 'your app', 'review-schema' ) );
	}

	/**
	 * Where the app keeps its MCP servers (step 1 of the prompt and the manual setup).
	 *
	 * @param string $app App key.
	 * @return string
	 */
	public static function where( $app ) {
		switch ( $app ) {
			case 'claude-code':
				return __( 'Add the server with the claude mcp add command below, in a terminal (user scope: it works in all your projects). Or add the JSON below to .mcp.json in your project folder (that project only; it holds the Authorization value, so never commit it). The command is for macOS and Linux shells; on Windows, use the JSON.', 'review-schema' );
			case 'claude-desktop':
				return __( 'Open or create the config file claude_desktop_config.json: in Claude Desktop, open Settings → Desktop app → Extensions and click Edit config under Local MCP servers (macOS: ~/Library/Application Support/Claude/claude_desktop_config.json; Windows: %APPDATA%\Claude\claude_desktop_config.json). Keep everything already in the file.', 'review-schema' );
			case 'codex':
				return __( 'Open or create the config file ~/.codex/config.toml (the Codex CLI, IDE extension and app share it). Keep everything already in the file.', 'review-schema' );
			case 'cursor':
				return __( 'Open or create ~/.cursor/mcp.json (all your projects) or .cursor/mcp.json in a project folder (that project only). Keep everything already in the file.', 'review-schema' );
		}

		return __( 'Open the configuration where your app lists MCP servers that run a local command (often a JSON file with an "mcpServers" block). Keep everything already in it.', 'review-schema' );
	}

	/**
	 * How to check the connection in the app (step 3 of the prompt).
	 *
	 * @param string $app App key.
	 * @return string
	 */
	public static function check( $app ) {
		switch ( $app ) {
			case 'claude-code':
				return __( 'Run claude mcp list (the server shows Connected) or /mcp in Claude Code.', 'review-schema' );
			case 'claude-desktop':
				/* translators: %s: the server name in the app's configuration. */
				return sprintf( __( 'Claude Desktop needs a full restart (quit it, then open it again); then, under Settings → Desktop app → Extensions → Local MCP servers, %s should show Running.', 'review-schema' ), self::server_key() );
			case 'codex':
				return __( 'Run codex mcp list, or /mcp in Codex.', 'review-schema' );
			case 'cursor':
				return __( 'Cursor’s MCP settings list the server: it should be enabled and show its tools.', 'review-schema' );
		}

		return __( 'Your app’s list of MCP servers should show it as connected.', 'review-schema' );
	}

	/**
	 * The one-line how-to inside the setup prompt with the placeholder (the
	 * MCP Setup page shows the box from views/pages/mcp-auth-howto.php, D27).
	 *
	 * @return string
	 */
	public static function auth_howto() {
		return sprintf(
			/* translators: 1: macOS / Linux command, 2: Windows PowerShell command. */
			__( 'Replace BASE64_OF_USERNAME_COLON_APPLICATION_PASSWORD with your login, a colon and the application password, base64-encoded. macOS / Linux: %1$s — Windows PowerShell: %2$s', 'review-schema' ),
			self::unix_command(),
			self::powershell_command()
		);
	}

	/** Placeholder for the login in the commands (D27). */
	const COMMAND_USERNAME = 'USERNAME';

	/** Placeholder for the application password in the commands (D27). */
	const COMMAND_SECRET = 'APPLICATION PASSWORD';

	/**
	 * The login as it goes into the commands' single-quoted string: the
	 * login when that is shell-safe (no single quote — PowerShell also ends
	 * a string at ‘ ’ ‚ ‛ —, backslash, colon or control character, valid
	 * UTF-8), else the USERNAME placeholder.
	 *
	 * @param string $login WordPress login ('' for the placeholder).
	 * @return string
	 */
	public static function command_login( $login = '' ) {
		$login = (string) $login;

		// Also no C1 or bidi control characters (a misleading command on screen).
		return '' !== $login && 1 !== preg_match( '/[\'\\\\:\x00-\x1f\x7f\x{80}-\x{9f}\x{200E}\x{200F}\x{2018}-\x{201B}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $login ) && false !== preg_match( '//u', $login ) ? $login : self::COMMAND_USERNAME;
	}

	/**
	 * macOS / Linux (Terminal): printf, never echo (echo adds a newline);
	 * tr -d removes the line breaks GNU base64 puts every 76 characters, so
	 * macOS and Linux give the same single-line value.
	 *
	 * @param string $login WordPress login ('' for the placeholder).
	 * @return string
	 */
	public static function unix_command( $login = '' ) {
		return "printf '%s' '" . self::command_login( $login ) . ':' . self::COMMAND_SECRET . "' | base64 | tr -d '\\n'";
	}

	/**
	 * Windows (PowerShell): the UTF-8 bytes, then Base64.
	 *
	 * @param string $login WordPress login ('' for the placeholder).
	 * @return string
	 */
	public static function powershell_command( $login = '' ) {
		return "[Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes('" . self::command_login( $login ) . ':' . self::COMMAND_SECRET . "'))";
	}

	/**
	 * The plain-HTTP note (only for http:// sites), or ''.
	 *
	 * @return string
	 */
	public static function http_note() {
		return self::is_http() ? __( 'This site uses http://, so the setup allows plain HTTP. Only for local or private sites. On a live site use HTTPS.', 'review-schema' ) : '';
	}

	/**
	 * The mcp-remote entry (Claude Desktop, Codex, other apps), exactly as
	 * Elementor's (D23.2): npx -y, the pinned package, the URL, "--header"
	 * and "Authorization: Basic …" as two args, "--allow-http" last only for
	 * http://. No env block.
	 *
	 * @param string $auth Authorization value (or AUTH_PLACEHOLDER).
	 * @return array
	 */
	public static function remote_entry( $auth ) {
		$args = [ '-y', self::MCP_REMOTE, self::server_url(), '--header', 'Authorization: ' . $auth ];
		if ( self::is_http() ) {
			$args[] = '--allow-http';
		}

		return [
			'command' => 'npx',
			'args'    => $args,
		];
	}

	/**
	 * The Windows note for the mcp-remote apps (spaces in args).
	 *
	 * @return string
	 */
	public static function windows_note() {
		return __( 'On Windows, if Claude Desktop or Cursor can’t connect, the space in “Authorization: Basic …” may be the cause. See the mcp-remote README for the environment-variable form (it also keeps the value out of the process list on shared computers).', 'review-schema' );
	}

	/**
	 * The native remote entry (Claude Code .mcp.json with "type": "http"; Cursor without type).
	 *
	 * @param string $auth Authorization value (or AUTH_PLACEHOLDER).
	 * @param bool   $type Add "type": "http" (Claude Code).
	 * @return array
	 */
	public static function http_entry( $auth, $type ) {
		$entry = [
			'url'     => self::server_url(),
			'headers' => [ 'Authorization' => (string) $auth ],
		];

		return $type ? [ 'type' => 'http' ] + $entry : $entry;
	}

	/**
	 * An "mcpServers" JSON document with this site's entry.
	 *
	 * @param array $entry Server entry.
	 * @return string
	 */
	public static function json( array $entry ) {
		return (string) wp_json_encode( [ 'mcpServers' => [ self::server_key() => $entry ] ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Codex's ~/.codex/config.toml table: mcp-remote with the same args (the
	 * header inline) and a longer start timeout for the first npx download.
	 *
	 * @param string $auth Authorization value (or AUTH_PLACEHOLDER).
	 * @return string
	 */
	public static function toml( $auth ) {
		$entry = self::remote_entry( $auth );
		$key   = self::toml_key( self::server_key() );
		$lines = [
			'[mcp_servers.' . $key . ']',
			'command = ' . self::toml_string( $entry['command'] ),
			'args = [' . implode( ', ', array_map( [ self::class, 'toml_string' ], $entry['args'] ) ) . ']',
			'startup_timeout_sec = 30',
		];

		return implode( "\n", $lines );
	}

	/**
	 * Claude Code's native command: claude mcp add --transport http (user
	 * scope; POSIX shell quoting). The header comes last: --header takes
	 * several values.
	 *
	 * @param string $auth Authorization value (or AUTH_PLACEHOLDER).
	 * @return string
	 */
	public static function command( $auth ) {
		return implode(
			" \\\n",
			[
				'claude mcp add --transport http --scope user',
				'  ' . self::shell_arg( self::server_key() ) . ' ' . self::shell_arg( self::server_url() ),
				'  --header ' . self::shell_arg( 'Authorization: ' . $auth ),
			]
		);
	}

	/**
	 * The configuration blocks of an app: [ id suffix, label, language, code ].
	 *
	 * @param string $app  App key.
	 * @param string $auth Authorization value (or AUTH_PLACEHOLDER).
	 * @return array<int,array{0:string,1:string,2:string,3:string}>
	 */
	public static function blocks( $app, $auth ) {
		switch ( $app ) {
			case 'claude-code':
				return [
					[ 'command', __( 'Command (user scope)', 'review-schema' ), 'sh', self::command( $auth ) ],
					[ 'json', __( 'Or .mcp.json (project scope)', 'review-schema' ), 'json', self::json( self::http_entry( $auth, true ) ) ],
				];
			case 'codex':
				return [ [ 'toml', '~/.codex/config.toml', 'toml', self::toml( $auth ) ] ];
			case 'claude-desktop':
				return [ [ 'json', 'claude_desktop_config.json', 'json', self::json( self::remote_entry( $auth ) ) ] ];
			case 'cursor':
				return [ [ 'json', 'mcp.json', 'json', self::json( self::http_entry( $auth, false ) ) ] ];
		}

		return [ [ 'json', __( '"mcpServers" configuration', 'review-schema' ), 'json', self::json( self::remote_entry( $auth ) ) ] ];
	}

	/**
	 * The alternative: @automattic/mcp-wordpress-remote with the login and
	 * password in env vars (For developers on MCP Docs; placeholders).
	 *
	 * @return string
	 */
	public static function wordpress_remote_json() {
		return self::json(
			[
				'command' => 'npx',
				'args'    => [ '-y', self::WORDPRESS_REMOTE ],
				'env'     => [
					'WP_API_URL'      => self::server_url(),
					'WP_API_USERNAME' => self::USERNAME_PLACEHOLDER,
					'WP_API_PASSWORD' => self::PASSWORD_PLACEHOLDER,
				],
			]
		);
	}

	/**
	 * The setup prompt for an app (plain text). With a password (Generate /
	 * Regenerate) the config blocks carry the real Authorization value;
	 * without (a saved setup) the placeholders and how to make the value.
	 *
	 * @param string      $app      App key.
	 * @param string      $username The user's login.
	 * @param string|null $password The new application password, or null for a saved setup.
	 * @return string
	 */
	public static function prompt( $app, $username, $password = null ) {
		$name = self::app_name( $app );
		$auth = null === $password ? null : self::auth_header( $username, $password );
		// D23.3: the login and the plain password only for Other (clients that ask for a username and password); the
		// four apps carry both only inside the Authorization value (a login can be an email address). Saved setups keep
		// the password placeholder line; their login is left out for the four apps too (text meant to be copied out).
		$other = 'other' === $app;
		$plain = null === $password || $other;
		$lines = [
			'other' === $app
				? __( 'Connect this app to my WordPress site through MCP.', 'review-schema' )
				/* translators: %s: AI app name, e.g. Claude Code. */
				: sprintf( __( 'Connect %s to my WordPress site through MCP.', 'review-schema' ), $name ),
			'',
			__( 'Connection details:', 'review-schema' ),
			/* translators: %s: MCP server URL. */
			'- ' . sprintf( __( 'Server URL: %s', 'review-schema' ), self::server_url() ),
		];
		if ( $other ) {
			/* translators: %s: WordPress login name. */
			$lines[] = '- ' . sprintf( __( 'Username: %s', 'review-schema' ), self::one_line( $username ) );
		}
		if ( $plain ) {
			/* translators: %s: application password. */
			$lines[] = '- ' . sprintf( __( 'Application password: %s', 'review-schema' ), null === $password ? self::PASSWORD_PLACEHOLDER : $password );
		}
		/* translators: %s: server name, e.g. plugindev-mcp-adapter-default-server. */
		$lines[] = '- ' . sprintf( __( 'Server name to use in the config: %s', 'review-schema' ), self::server_key() );
		if ( ! $plain && $auth ) {
			$lines[] = __( 'The Authorization value below already contains your username and application password; keep it private.', 'review-schema' );
		}
		$lines[] = '';
		$lines[] = __( 'Please:', 'review-schema' );
		$lines[] = '1. ' . self::where( $app );
		if ( ! $auth ) {
			$lines[] = '2. ' . __( 'Add this server.', 'review-schema' ) . ' ' . self::auth_howto();
		} elseif ( $plain ) {
			$lines[] = '2. ' . __( 'Add this server (the Authorization value is the login and application password above, base64-encoded):', 'review-schema' );
		} else {
			$lines[] = '2. ' . __( 'Add this server (the Authorization value is your username and application password, base64-encoded):', 'review-schema' );
		}
		foreach ( self::blocks( $app, $auth ? $auth : self::AUTH_PLACEHOLDER ) as $i => $block ) {
			if ( $i ) {
				$lines[] = $block[1] . ':';
			}
			$fence   = self::fence( $block[3] );
			$lines[] = $fence . $block[2];
			$lines[] = $block[3];
			$lines[] = $fence;
		}
		if ( self::is_http() ) {
			$lines[] = self::http_note();
		}
		/* translators: 1: AI app name, 2: where the app shows connected servers. */
		$lines[] = '3. ' . sprintf( __( 'Restart %1$s if needed and check that the server is connected. %2$s', 'review-schema' ), $name, self::check( $app ) );
		$lines[] = '';
		$lines[] = __( 'Then confirm by listing the SchemaEngine AI tools you can use.', 'review-schema' );

		return implode( "\n", $lines );
	}

	/**
	 * A Markdown code fence longer than any backtick run in the code, so a
	 * value can never close the block early.
	 *
	 * @param string $code Code.
	 * @return string
	 */
	public static function fence( $code ) {
		$longest = 0;
		if ( preg_match_all( '/`+/', (string) $code, $runs ) ) {
			$longest = max( array_map( 'strlen', $runs[0] ) );
		}

		return str_repeat( '`', max( 3, $longest + 1 ) );
	}

	/**
	 * A TOML basic string. JSON's string escapes (\" \\ \b \f \n \r \t \uXXXX)
	 * are all valid TOML; slashes and Unicode stay as they are.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function toml_string( $value ) {
		return (string) wp_json_encode( (string) $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * A TOML key: bare when it is only A–Z, a–z, 0–9, "_" and "-", else quoted.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function toml_key( $key ) {
		return preg_match( '/^[A-Za-z0-9_-]+$/', (string) $key ) ? (string) $key : self::toml_string( $key );
	}

	/**
	 * One POSIX shell argument: as is when it holds only safe characters
	 * (A–Z, a–z, 0–9 and @ % + = : , . / _ -), else single-quoted with a
	 * single quote as '\''.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function shell_arg( $value ) {
		$value = (string) $value;
		if ( '' !== $value && preg_match( '#^[A-Za-z0-9@%+=:,./_-]+$#', $value ) ) {
			return $value;
		}

		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}

	/**
	 * A value on one line: line breaks and other control characters become spaces.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function one_line( $value ) {
		$clean = preg_replace( '/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', (string) $value );

		return null === $clean ? '' : $clean;
	}
}
