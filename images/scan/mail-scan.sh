#!/bin/sh
# Starts the virus scan of incoming mail (quadlet.MailScanUnit): clamd, and then clamav-milter,
# which connects the mail server to clamd. If one of them stops, the script ends with an error,
# and systemd starts the container again. The settings are in /etc/clamav/clamd.conf and
# /etc/clamav/clamav-milter.conf.
set -eu
# clamd and clamav-milter write their log to the console. All of it goes to stderr.
exec 1>&2

clamd_pid=""
milter_pid=""
# stop_programs stops clamd and clamav-milter, and waits until they end.
stop_programs() {
	kill -TERM "$clamd_pid" 2>/dev/null || true
	if [ -n "$milter_pid" ]; then
		kill -TERM "$milter_pid" 2>/dev/null || true
	fi
	wait
}
# podman stops the container with SIGTERM.
trap 'trap - TERM INT; stop_programs; exit 143' TERM INT

clamd &
clamd_pid=$!
# clamd loads the signatures before it opens its socket. This takes about 10 seconds with the
# full signatures, and more on a slow server. clamav-milter starts when clamd answers, because
# until then it asks the senders of all messages to send them again later.
deadline=$(($(date +%s) + 300))
until clamdscan --ping 1 >/dev/null 2>&1; do
	if ! kill -0 "$clamd_pid" 2>/dev/null; then
		echo "cf-mail-scan: clamd stopped before it was ready." >&2
		exit 1
	fi
	if [ "$(date +%s)" -ge "$deadline" ]; then
		echo "cf-mail-scan: clamd was not ready after 300 seconds." >&2
		stop_programs
		exit 1
	fi
	sleep 1 &
	wait $! || true
done
clamav-milter &
milter_pid=$!
echo "cf-mail-scan: clamd is ready. clamav-milter started." >&2

while kill -0 "$clamd_pid" 2>/dev/null && kill -0 "$milter_pid" 2>/dev/null; do
	sleep 2 &
	wait $! || true
done
if kill -0 "$clamd_pid" 2>/dev/null; then
	echo "cf-mail-scan: clamav-milter stopped." >&2
else
	echo "cf-mail-scan: clamd stopped." >&2
fi
stop_programs
exit 1
