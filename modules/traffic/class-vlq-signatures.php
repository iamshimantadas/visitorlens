<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Knowledge base: AI crawlers / user-triggered AI agents, hosting networks, signed-agent vendors.
 * Pure data + pure matching functions (no WordPress calls) so they can be unit-tested.
 */
class VLQ_Signatures {

	/**
	 * name => [ UA regex, type, vendor ]
	 * type "crawler" = automatic collection (training / search index); "agent" = fetches on behalf of a person.
	 */
	public static function ai() {
		return array(
			// ---- user-triggered fetchers / agents ----
			'ChatGPT-User'     => array( '/ChatGPT-User/i', 'agent', 'OpenAI' ),
			'ChatGPT Agent'    => array( '/ChatGPT[ -]Agent|OpenAI[ -]Operator/i', 'agent', 'OpenAI' ),
			'Claude-User'      => array( '/Claude-User/i', 'agent', 'Anthropic' ),
			'Perplexity-User'  => array( '/Perplexity-User/i', 'agent', 'Perplexity' ),
			'MistralAI-User'   => array( '/MistralAI-User/i', 'agent', 'Mistral' ),
			'DuckAssistBot'    => array( '/DuckAssistBot/i', 'agent', 'DuckDuckGo' ),
			'Meta-ExternalFetcher' => array( '/meta-externalfetcher/i', 'agent', 'Meta' ),
			'Gemini-Deep-Research' => array( '/Gemini-Deep-Research/i', 'agent', 'Google' ),
			'Google-NotebookLM' => array( '/Google-NotebookLM/i', 'agent', 'Google' ),
			'Manus'            => array( '/Manus-User|ManusBot/i', 'agent', 'Manus' ),
			// ---- automatic AI crawlers ----
			'GPTBot'           => array( '/GPTBot/i', 'crawler', 'OpenAI' ),
			'OAI-SearchBot'    => array( '/OAI-SearchBot/i', 'crawler', 'OpenAI' ),
			'ClaudeBot'        => array( '/ClaudeBot|Claude-Web|anthropic-ai/i', 'crawler', 'Anthropic' ),
			'Claude-SearchBot' => array( '/Claude-SearchBot/i', 'crawler', 'Anthropic' ),
			'PerplexityBot'    => array( '/PerplexityBot/i', 'crawler', 'Perplexity' ),
			'Google AI crawler' => array( '/Google-CloudVertexBot|Google-Extended|GoogleOther/i', 'crawler', 'Google' ),
			'Meta AI crawler'  => array( '/meta-externalagent|FacebookBot/i', 'crawler', 'Meta' ),
			'Amazonbot'        => array( '/Amazonbot/i', 'crawler', 'Amazon' ),
			'Applebot-Extended' => array( '/Applebot-Extended/i', 'crawler', 'Apple' ),
			'Bytespider'       => array( '/Bytespider|TikTokSpider/i', 'crawler', 'ByteDance' ),
			'CCBot'            => array( '/CCBot/i', 'crawler', 'Common Crawl' ),
			'Cohere'           => array( '/cohere-ai|cohere-training-data-crawler/i', 'crawler', 'Cohere' ),
			'Diffbot'          => array( '/Diffbot/i', 'crawler', 'Diffbot' ),
			'PhindBot'         => array( '/PhindBot/i', 'crawler', 'Phind' ),
			'YouBot'           => array( '/YouBot/i', 'crawler', 'You.com' ),
			'Other AI crawler' => array( '/ImagesiftBot|Omgili|AI2Bot|Timpibot|PanguBot|ICC-Crawler|Webzio|Kangaroo Bot|ProRataInc|Scrapy-AI/i', 'crawler', 'Other' ),
		);
	}

	/** @return array{name:string,type:string,vendor:string}|null */
	public static function match_ai( $ua, $custom = array() ) {
		$ua = (string) $ua;
		if ( '' === $ua ) {
			return null;
		}
		foreach ( self::ai() as $name => $d ) {
			if ( preg_match( $d[0], $ua ) ) {
				return array( 'name' => $name, 'type' => $d[1], 'vendor' => $d[2] );
			}
		}
		foreach ( (array) $custom as $needle => $type ) {
			if ( '' !== $needle && false !== stripos( $ua, (string) $needle ) ) {
				return array( 'name' => (string) $needle, 'type' => 'agent' === $type ? 'agent' : 'crawler', 'vendor' => 'Custom' );
			}
		}
		return null;
	}

	/** Parse the admin "custom user-agent" textarea: one "needle" or "needle|agent" per line. */
	public static function parse_custom( $text ) {
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$p      = array_map( 'trim', explode( '|', $line, 2 ) );
			$needle = substr( $p[0], 0, 60 );
			if ( '' !== $needle ) {
				$out[ $needle ] = ( isset( $p[1] ) && 'agent' === strtolower( $p[1] ) ) ? 'agent' : 'crawler';
			}
		}
		return $out;
	}

	/** Is the network name a hosting / cloud provider (a human is rarely browsing from there)? */
	public static function is_hosting( $isp ) {
		$isp = (string) $isp;
		if ( '' === $isp ) {
			return false;
		}
		return (bool) preg_match( '/amazon|\baws\b|google (cloud|llc)|microsoft (corp|azure)|azure|digitalocean|digital ocean|hetzner|\bovh|linode|akamai (connected|technologies)|vultr|choopa|leaseweb|contabo|oracle (cloud|corp)|alibaba|tencent|scaleway|\bm247\b|datacamp|packet ?host|hostinger|hosting|data ?cent(er|re)|colocation|cloud ?(flare|front)|\bvps\b|\bserver/i', $isp );
	}

	/** Vendor hint from a (possibly quoted) Signature-Agent header value. Unverified. */
	public static function vendor_from_signature_agent( $value ) {
		$v = trim( (string) $value, " \t\"'" );
		if ( '' === $v ) {
			return '';
		}
		$host = strtolower( (string) parse_url( ( false === strpos( $v, '://' ) ? 'https://' : '' ) . $v, PHP_URL_HOST ) );
		$map  = array(
			'openai.com' => 'OpenAI', 'chatgpt.com' => 'OpenAI', 'anthropic.com' => 'Anthropic', 'claude.ai' => 'Anthropic',
			'perplexity.ai' => 'Perplexity', 'google.com' => 'Google', 'googleusercontent.com' => 'Google', 'mistral.ai' => 'Mistral',
			'browserbase.com' => 'Browserbase', 'cloudflare.com' => 'Cloudflare',
		);
		foreach ( $map as $dom => $name ) {
			if ( $host === $dom || ( strlen( $host ) > strlen( $dom ) && substr( $host, -strlen( $dom ) - 1 ) === '.' . $dom ) ) {
				return $name;
			}
		}
		return substr( preg_replace( '/[^a-z0-9.\-]/', '', $host ), 0, 40 );
	}
}
