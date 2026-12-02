use serde::Serialize;
use std::collections::HashMap;

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "UPPERCASE")]
pub enum LogLevel {
    Critical,
    Error,
    Warning,
    Info,
    Debug,
}

impl LogLevel {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Critical => "CRITICAL",
            Self::Error => "ERROR",
            Self::Warning => "WARNING",
            Self::Info => "INFO",
            Self::Debug => "DEBUG",
        }
    }

    pub fn is_error_or_critical(self) -> bool {
        matches!(self, Self::Critical | Self::Error)
    }

    pub fn is_warning_or_above(self) -> bool {
        matches!(self, Self::Critical | Self::Error | Self::Warning)
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum StoreMode {
    ErrorsOnly,
    ErrorsAndWarnings,
    All,
}

impl StoreMode {
    pub fn parse(raw: Option<&str>) -> Self {
        match raw.unwrap_or("errors_and_warnings") {
            "errors_only" => Self::ErrorsOnly,
            "all" => Self::All,
            _ => Self::ErrorsAndWarnings,
        }
    }

    pub fn should_persist(self, level: LogLevel) -> bool {
        match self {
            Self::ErrorsOnly => level.is_error_or_critical(),
            Self::ErrorsAndWarnings => level.is_warning_or_above(),
            Self::All => true,
        }
    }
}

#[derive(Debug, Clone)]
pub struct ParsedLine {
    pub line_number: i64,
    pub level: LogLevel,
    pub channel: Option<String>,
    pub logged_at: Option<String>,
    pub signature: String,
    pub message: String,
    pub raw_line: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct PatternSummary {
    pub signature: String,
    pub level: String,
    pub count: u64,
    pub sample_message: String,
}

#[derive(Debug, Default)]
pub struct StreamStats {
    pub total_bytes: i64,
    pub total_lines: i64,
    pub critical_count: i64,
    pub error_count: i64,
    pub warning_count: i64,
    pub info_count: i64,
    pub debug_count: i64,
    patterns: HashMap<String, PatternAccumulator>,
}

#[derive(Debug)]
struct PatternAccumulator {
    level: LogLevel,
    count: u64,
    sample_message: String,
}

impl StreamStats {
    pub fn record(&mut self, parsed: &ParsedLine) {
        self.total_lines += 1;
        match parsed.level {
            LogLevel::Critical => self.critical_count += 1,
            LogLevel::Error => self.error_count += 1,
            LogLevel::Warning => self.warning_count += 1,
            LogLevel::Info => self.info_count += 1,
            LogLevel::Debug => self.debug_count += 1,
        }

        if parsed.level.is_warning_or_above() && !parsed.signature.is_empty() {
            let entry = self
                .patterns
                .entry(parsed.signature.clone())
                .or_insert_with(|| PatternAccumulator {
                    level: parsed.level,
                    count: 0,
                    sample_message: truncate_str(&parsed.message, 220),
                });
            entry.count += 1;
        }
    }

    pub fn top_patterns(&self, limit: usize) -> Vec<PatternSummary> {
        let mut items: Vec<_> = self
            .patterns
            .iter()
            .map(|(sig, acc)| PatternSummary {
                signature: sig.clone(),
                level: acc.level.as_str().to_string(),
                count: acc.count,
                sample_message: acc.sample_message.clone(),
            })
            .collect();

        items.sort_by(|a, b| b.count.cmp(&a.count).then_with(|| a.signature.cmp(&b.signature)));
        items.truncate(limit);
        items
    }
}

/// Parse a single log line without regex backtracking so throughput stays predictable on huge streams.
/// Supports:
///   1. Laravel/Monolog: `[2026-12-02 23:45:10] production.ERROR: Message ...`
///   2. Bracketed/ISO prefix: `2026-12-02T23:45:10Z ERROR [channel] Message` or `[ERROR] Message`
///   3. Nginx/HTTP/Unstructured fallback with keyword + 5xx/4xx status detection
pub fn parse_log_line(line_number: i64, raw: &str) -> ParsedLine {
    let trimmed = raw.trim_end_matches(&['\r', '\n'][..]);

    if let Some(parsed) = try_parse_laravel(line_number, trimmed) {
        return parsed;
    }

    if let Some(parsed) = try_parse_structured_prefix(line_number, trimmed) {
        return parsed;
    }

    let level = detect_level_heuristic(trimmed);
    let message = trimmed.trim().to_string();
    let signature = normalize_signature(&message);

    ParsedLine {
        line_number,
        level,
        channel: extract_nginx_channel(trimmed),
        logged_at: extract_leading_timestamp(trimmed),
        signature,
        message,
        raw_line: trimmed.to_string(),
    }
}

fn try_parse_laravel(line_number: i64, line: &str) -> Option<ParsedLine> {
    // Expected prefix: `[YYYY-MM-DD HH:MM:SS] channel.LEVEL: message`
    let after_open = line.strip_prefix('[')?;
    let close_idx = after_open.find(']')?;
    let timestamp = after_open[..close_idx].trim();

    if timestamp.len() < 10 || !timestamp.as_bytes()[0].is_ascii_digit() {
        return None;
    }

    let rest = after_open[close_idx + 1..].trim_start();
    let colon_idx = rest.find(": ")?;
    let tag = &rest[..colon_idx];
    let dot_idx = tag.rfind('.')?;

    let channel = tag[..dot_idx].trim();
    let level_str = tag[dot_idx + 1..].trim();
    let level = parse_level_token(level_str)?;
    let message = rest[colon_idx + 2..].trim().to_string();

    Some(ParsedLine {
        line_number,
        level,
        channel: (!channel.is_empty()).then(|| truncate_str(channel, 64)),
        logged_at: Some(truncate_str(timestamp, 64)),
        signature: normalize_signature(&message),
        message,
        raw_line: line.to_string(),
    })
}

fn try_parse_structured_prefix(line_number: i64, line: &str) -> Option<ParsedLine> {
    let mut parts = line.split_whitespace();
    let first = parts.next()?;

    // Case A: `[ERROR] ...`
    if let Some(inner) = first.strip_prefix('[').and_then(|s| s.strip_suffix(']')) {
        if let Some(level) = parse_level_token(inner) {
            let remainder = line[first.len()..].trim_start();
            let (channel, message) = extract_optional_bracket_channel(remainder);
            return Some(ParsedLine {
                line_number,
                level,
                channel,
                logged_at: None,
                signature: normalize_signature(message),
                message: message.to_string(),
                raw_line: line.to_string(),
            });
        }
    }

    // Case B: `2026-12-02T23:45:10Z ERROR [auth] ...`
    if looks_like_timestamp(first) {
        let second = parts.next()?;
        let level_token = second.trim_matches(&['[', ']', ':'][..]);
        if let Some(level) = parse_level_token(level_token) {
            let after_ts = line[first.len()..].trim_start();
            let after_level = after_ts[second.len()..].trim_start();
            let (channel, message) = extract_optional_bracket_channel(after_level);
            return Some(ParsedLine {
                line_number,
                level,
                channel,
                logged_at: Some(truncate_str(first, 64)),
                signature: normalize_signature(message),
                message: message.to_string(),
                raw_line: line.to_string(),
            });
        }
    }

    None
}

fn extract_optional_bracket_channel(s: &str) -> (Option<String>, &str) {
    if let Some(after_open) = s.strip_prefix('[') {
        if let Some(close_idx) = after_open.find(']') {
            let chan = after_open[..close_idx].trim();
            let rest = after_open[close_idx + 1..].trim_start();
            if !chan.is_empty() && chan.len() <= 48 && !chan.contains(' ') {
                return (Some(chan.to_string()), rest);
            }
        }
    }
    (None, s)
}

fn parse_level_token(token: &str) -> Option<LogLevel> {
    if token.eq_ignore_ascii_case("CRITICAL")
        || token.eq_ignore_ascii_case("CRIT")
        || token.eq_ignore_ascii_case("FATAL")
        || token.eq_ignore_ascii_case("EMERGENCY")
        || token.eq_ignore_ascii_case("EMERG")
        || token.eq_ignore_ascii_case("ALERT")
    {
        Some(LogLevel::Critical)
    } else if token.eq_ignore_ascii_case("ERROR") || token.eq_ignore_ascii_case("ERR") {
        Some(LogLevel::Error)
    } else if token.eq_ignore_ascii_case("WARNING") || token.eq_ignore_ascii_case("WARN") {
        Some(LogLevel::Warning)
    } else if token.eq_ignore_ascii_case("INFO") || token.eq_ignore_ascii_case("NOTICE") {
        Some(LogLevel::Info)
    } else if token.eq_ignore_ascii_case("DEBUG") || token.eq_ignore_ascii_case("TRACE") {
        Some(LogLevel::Debug)
    } else {
        None
    }
}

fn detect_level_heuristic(line: &str) -> LogLevel {
    // Stack trace continuation lines belong at Error visibility only if explicitly marked;
    // otherwise inspect uppercase tokens in a single scan.
    let upper = line.to_ascii_uppercase();

    if upper.contains("[EMERG]")
        || upper.contains("[CRIT]")
        || upper.contains("FATAL")
        || upper.contains("PANIC")
        || upper.contains("OUT OF MEMORY")
    {
        return LogLevel::Critical;
    }

    if upper.contains("[ERROR]")
        || upper.contains(" ERROR ")
        || upper.contains("EXCEPTION")
        || upper.contains("SQLSTATE[")
        || upper.contains(" 500 ")
        || upper.contains(" 502 ")
        || upper.contains(" 503 ")
        || upper.contains(" 504 ")
    {
        return LogLevel::Error;
    }

    if upper.contains("[WARN]")
        || upper.contains(" WARNING ")
        || upper.contains("TIMEOUT")
        || upper.contains("DEPRECATED")
        || upper.contains(" 429 ")
        || upper.contains(" 404 ")
    {
        return LogLevel::Warning;
    }

    if upper.contains("[DEBUG]") || upper.starts_with('#') || upper.starts_with("STACK TRACE") {
        return LogLevel::Debug;
    }

    LogLevel::Info
}

fn extract_nginx_channel(line: &str) -> Option<String> {
    if line.contains("HTTP/1.") || line.contains("HTTP/2") {
        Some("http".to_string())
    } else {
        None
    }
}

fn extract_leading_timestamp(line: &str) -> Option<String> {
    let first = line.split_whitespace().next()?;
    looks_like_timestamp(first).then(|| truncate_str(first, 64))
}

fn looks_like_timestamp(token: &str) -> bool {
    let bytes = token.as_bytes();
    bytes.len() >= 10
        && bytes[0].is_ascii_digit()
        && bytes[1].is_ascii_digit()
        && bytes[2].is_ascii_digit()
        && bytes[3].is_ascii_digit()
        && (bytes[4] == b'-' || bytes[4] == b'/')
}

/// Normalize variable tokens (numbers, hex/UUID-like tokens, quoted payloads) into placeholders
/// so similar errors group together cleanly without running regexes.
pub fn normalize_signature(message: &str) -> String {
    // Strip trailing JSON context like ` {"userId":123}` common in Monolog lines
    let core = message.split(" {\"exception\"").next().unwrap_or(message);
    let core = core.split(" {").next().unwrap_or(core).trim();

    let mut out = String::with_capacity(core.len().min(200));
    let mut chars = core.chars().peekable();

    while let Some(c) = chars.next() {
        if out.len() >= 200 {
            break;
        }

        if c == '"' || c == '\'' {
            let quote = c;
            out.push_str("<str>");
            for next_c in chars.by_ref() {
                if next_c == quote {
                    break;
                }
            }
            continue;
        }

        if c.is_ascii_digit() {
            let mut token = String::from(c);
            while let Some(&peek) = chars.peek() {
                if peek.is_ascii_alphanumeric() || peek == '.' || peek == '-' || peek == ':' {
                    token.push(peek);
                    chars.next();
                } else {
                    break;
                }
            }
            if token.contains('-') && token.len() >= 16 {
                out.push_str("<id>");
            } else if token.chars().filter(|&ch| ch == '.').count() == 3 {
                out.push_str("<ip>");
            } else {
                out.push_str("<num>");
            }
            continue;
        }

        out.push(c);
    }

    out.trim().to_string()
}

fn truncate_str(s: &str, max_bytes: usize) -> String {
    if s.len() <= max_bytes {
        return s.to_string();
    }
    let mut end = max_bytes;
    while !s.is_char_boundary(end) && end > 0 {
        end -= 1;
    }
    s[..end].to_string()
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn parses_laravel_monolog_error() {
        let line = "[2026-12-02 23:45:10] production.ERROR: Connection refused for user 4291 {\"user_id\":4291}";
        let parsed = parse_log_line(1, line);
        assert_eq!(parsed.level, LogLevel::Error);
        assert_eq!(parsed.channel.as_deref(), Some("production"));
        assert_eq!(parsed.logged_at.as_deref(), Some("2026-12-02 23:45:10"));
        assert_eq!(parsed.signature, "Connection refused for user <num>");
    }

    #[test]
    fn parses_iso_structured_warning() {
        let line = "2026-12-02T23:45:10Z WARN [redis] Latency spike 145ms on 10.0.1.42";
        let parsed = parse_log_line(7, line);
        assert_eq!(parsed.level, LogLevel::Warning);
        assert_eq!(parsed.channel.as_deref(), Some("redis"));
        assert_eq!(parsed.signature, "Latency spike <num> on <ip>");
    }

    #[test]
    fn groups_top_patterns_by_frequency() {
        let mut stats = StreamStats::default();
        for i in 1..=3 {
            let p = parse_log_line(
                i,
                &format!("[2026-12-02 10:00:0{i}] local.ERROR: Failed job {i}00"),
            );
            stats.record(&p);
        }
        let top = stats.top_patterns(5);
        assert_eq!(top.len(), 1);
        assert_eq!(top[0].count, 3);
        assert_eq!(top[0].signature, "Failed job <num>");
    }
}
