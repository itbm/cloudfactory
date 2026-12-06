package quadlet

import (
	"fmt"
	"strings"
)

// The virus scan of incoming mail (docs/architecture.md#virus-scan-of-incoming-mail). The Unix
// user cf-mail-scan runs clamd and clamav-milter in one container of the image of the malware
// scanner. The mail server sends each message from the internet to clamav-milter.

// MailScan is the input for the unit of the virus scanner of a mail server.
type MailScan struct {
	Image  string
	Gvisor Runtime
	// SignatureDir holds the signatures of the malware scanner. Only cf-scan can write it.
	SignatureDir string
}

// MailScanCommand is the start script of the virus scanner in the image of the malware scanner
// (images/scan/mail-scan.sh). It starts clamd, and then clamav-milter when clamd is ready.
const MailScanCommand = "/usr/local/bin/cf-mail-scan"

// MailScanUnit gives the container unit of the virus scanner. The scanner opens no
// connection: it only answers the mail server. The signatures are read-only.
func MailScanUnit(m MailScan) string {
	lines := []string{
		"[Unit]",
		"Description=Cloudfactory virus scan of incoming mail",
		"",
		"[Container]",
		"ContainerName=cf-mail-scan",
		// clamav-milter writes the host name in the header X-Virus-Scanned.
		"HostName=cf-mail-scan",
		"Image=" + m.Image,
		"Pull=never",
		"GlobalArgs=" + m.Gvisor.GlobalArgs(),
		"Network=" + PastaNetwork,
		// Only the mail server connects to the scanner. The firewall lets only root and the
		// Unix user of the mail server connect to the port (the set service_access).
		fmt.Sprintf("PublishPort=%s:%d:%d", ServiceAddress, MailScanPort, MailScanPort),
		// The scanner reads the signatures that cf-scan updates. As in the scan of a website,
		// the volume does not change the label: the unit of the update gives it.
		"Volume=" + m.SignatureDir + ":" + ScanSignatures + ":ro",
		"Exec=" + MailScanCommand,
		"NoNewPrivileges=true",
		"DropCapability=all",
		// clamd and clamav-milter run as cf-mail-scan.
		"UserNS=keep-id",
		"ReadOnly=true",
		// clamd keeps its socket and the parts of each message in /tmp.
		"Tmpfs=/tmp",
		"LogDriver=journald",
		"",
		"[Service]",
		"Restart=always",
		"RestartSec=10",
		// The image is on the server (Pull=never): the start only examines it.
		"TimeoutStartSec=300",
		// The limits are on the cgroup of the service (Runtime.GlobalArgs). clamd uses about
		// 1.1 GB for the signatures.
		"MemoryMax=2G",
		"MemorySwapMax=0",
		"TasksMax=256",
		"",
		"[Install]",
		"WantedBy=default.target",
		"",
	}
	return Header + strings.Join(lines, "\n")
}
