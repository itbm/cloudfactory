# DNS zones and their records

This guide tells customers, resellers and administrators how to write the records of a DNS
zone in the panel. A zone is on the DNS servers of the panel, or at an external DNS provider,
for example Cloudflare. The records have the same form in the two cases.

To make a server a DNS server, to make a zone, to import a zone file and to use an external
DNS provider, refer to [DNS hosting](installation.md#dns-hosting) in the installation guide.

## Add a record

1. On the **DNS** page, open the zone.
2. Select **Add record**.
3. Select the type.
4. Type the name. Leave the name empty, or type `@`, for the domain itself.
5. Type the value. Refer to [Record types](#record-types).
6. For an MX, SRV, HTTPS or SVCB record, type the priority.
7. Select the TTL.
8. Select **Add record**.

With the CLI:

```sh
cf dns add example.com MX @ mx1.example.net --priority 10
cf dns add example.com HTTPS @ ". alpn=h3,h2" --priority 1
```

The panel checks each record before it keeps it. These rules apply to all types:

- The name is `@`, `*` for a wildcard, or labels, for example `www`, `_dmarc` or `*.dev`. The
  full name has at most 253 characters.
- The TTL is from 60 seconds to 7 days.
- A name with a CNAME record has no other records. The domain itself has no CNAME record.
- The panel keeps the NS records of the domain itself. You add NS records only for a
  sub-domain.
- A zone has at most 1000 records.
- The panel writes a host name in lower case, with no dot at the end.

## Record types

| Type | Value | Example of a value |
| ---- | ----- | ------------------ |
| A | An IPv4 address. | `203.0.113.10` |
| AAAA | An IPv6 address. | `2001:db8::10` |
| CNAME | The full host name that the name is an alias of. | `shop.example.net` |
| HTTPS | The target and the SvcParams of an HTTPS service. The priority is in its own field. Refer to [HTTPS and SVCB records](#https-and-svcb-records). | `. alpn=h3,h2` |
| SVCB | The target and the SvcParams of a different service. The priority is in its own field. | `svc.example.net alpn=h2 port=8443` |
| MX | The full host name of a mail server. The priority is in its own field. | `mx1.example.net` |
| TXT | A text with no quotation marks, up to 2048 characters. | `v=spf1 include:example.net -all` |
| SRV | The weight, the port and the host name of the service. The priority is in its own field. | `5 5060 sip.example.net` |
| CAA | The flags, the tag and a value in quotation marks. | `0 issue "letsencrypt.org"` |
| TLSA | The usage, the selector, the matching type and the data of a certificate. Refer to [TLSA records](#tlsa-records). | `3 1 1 2236bc74006fa2d31e9fc6a3c62ae7056dba0722f215f68b243f81e6a733ee66` |
| NS | The name server of a sub-domain. | `ns1.example.net` |
| DS | The key tag, the algorithm, the digest type and the digest of the DNSSEC key of a sub-domain. Refer to [DS records](#ds-records). | `12345 13 2 D0BAF1297BC6A7C6EE1A8F1A9A8D4A1E5B3C2D1E0F9A8B7C6D5E4F3A2B1C0D9E` |

The panel and the agent check the values with the same rules
([schema/input-rules.json](../schema/input-rules.json)) and the same test cases
([schema/dns-record-vectors.json](../schema/dns-record-vectors.json)).

### HTTPS and SVCB records

An HTTPS record tells a browser how to connect to a website: for example with HTTP/3, at a
different port, or at a different host (RFC 9460). An SVCB record gives the same data for a
different protocol, for example DNS over TLS.

The priority (the SvcPriority) is from 0 to 65535:

- **0** is the alias mode. The record sends the client to a different name. The value has only
  the target, for example `cdn.provider.example`.
- **1 to 65535** is the service mode. The value has the target and the parameters. A client
  uses the record with the lowest priority first.

The value is the target, then the parameters (SvcParams), with a space between them:

- The target `.` is the name of the record itself. A different target is a full host name.
- The panel takes these parameters:

  | Parameter | Value | Example |
  | --------- | ----- | ------- |
  | `mandatory` | The other parameters of the record that a client must know, with commas. | `mandatory=alpn,port` |
  | `alpn` | The protocols (ALPN IDs), with commas. | `alpn=h3,h2` |
  | `no-default-alpn` | No value. The service does not use the default protocol. | `no-default-alpn` |
  | `port` | One port from 0 to 65535. | `port=8443` |
  | `ipv4hint` | IPv4 addresses, with commas. | `ipv4hint=203.0.113.10` |
  | `ech` | The ECH configuration list in Base64, as your server or CDN gives it. | `ech=` and the Base64 text |
  | `ipv6hint` | IPv6 addresses, with commas. | `ipv6hint=2001:db8::10` |

These rules apply to the parameters:

- Write each parameter one time.
- Write a list with commas and with no spaces.
- Do not use quotation marks or backslashes.
- An ALPN ID has lower-case letters, digits, dots, hyphens, underscores and slashes.
- In a list of ALPN IDs, each ID before the last ID has 2 or more characters. The DNS servers
  of the panel (Knot DNS) cannot load a list with a shorter ID there. All the registered ALPN
  IDs have 2 or more characters.
- `mandatory` names only other parameters of the same record.
- `no-default-alpn` needs `alpn` in the same record.
- The panel does not take other parameters, for example `dohpath` or `key65000`.

The panel keeps the parameters in the order of their numbers. For example, you type
`port=8443 alpn=h2`, and the panel keeps `alpn=h2 port=8443`.

Keep the A and AAAA records of the name. A client that does not use HTTPS records uses them.
An HTTPS record is not a CNAME record, so the domain itself can have an HTTPS record with the
priority 0.

Examples:

| Name | Type | Priority | Value | Function |
| ---- | ---- | -------- | ----- | -------- |
| `@` | HTTPS | 1 | `. alpn=h3,h2` | The website of the domain also takes HTTP/3. |
| `@` | HTTPS | 0 | `cdn.provider.example` | An alias of the domain itself to a CDN. |
| `www` | HTTPS | 1 | `. alpn=h2 port=8443 ipv4hint=203.0.113.10` | The website is at the port 8443. |
| `_dns` | SVCB | 1 | `dns.example.net alpn=dot port=853` | DNS over TLS at `dns.example.net`. |

### TLSA records

A TLSA record gives the certificate of a TLS service for DANE (RFC 6698), for example for a
mail server.

The name starts with the port and the protocol, then comes the name of the host:

- `_443._tcp` for HTTPS on the domain itself.
- `_443._tcp.www` for HTTPS on `www`.
- `_25._tcp.mail` for SMTP on `mail`.

The protocol is `tcp`, `udp` or `sctp`.

The value has four parts, with a space between them:

1. The usage: 0 to 3. Use 3 (DANE-EE) for the certificate of your own server, or 2 (DANE-TA)
   for the certificate of your certificate authority.
2. The selector: 0 for the full certificate, or 1 for its public key.
3. The matching type: 0 for the full data, 1 for SHA-256, or 2 for SHA-512.
4. The data in hexadecimal: 64 digits for the matching type 1, 128 digits for 2, and at most
   4096 digits for 0.

The panel keeps the data in lower case, with no spaces.

To get the data of the usage 3, the selector 1 and the matching type 1 from a certificate,
run this command:

```sh
openssl x509 -in cert.pem -noout -pubkey | openssl pkey -pubin -outform DER | openssl dgst -sha256
```

A client trusts a TLSA record only when the zone has DNSSEC. Turn on DNSSEC for the zone. The
panel does not change a TLSA record when a certificate changes. Before the server uses a new
key, add the TLSA record of the new key. Remove the old record after the change.

### DS records

A DS record gives the DNSSEC key of a sub-domain that has different name servers, for example
`shop.example.com` at a different DNS provider. The zone itself has no DS record in the zone.
For the DS record of the zone itself, refer to [DNSSEC](installation.md#dnssec): the panel
gives it, and you give it to the registrar of the domain.

To add the DS record of a sub-domain:

1. Add the NS records of the sub-domain, for example `shop` NS `ns1.shop-dns.example`.
2. Get the DS record of the sub-domain from its DNS provider.
3. Add the DS record with the same name, for example `shop`.

These rules apply:

- The name is not `@` and not a wildcard.
- The zone must have an NS record with the same name.
- The algorithm is 8, 10, 13, 14, 15 or 16. The panel does not take older algorithms.
- The digest type is 2 (SHA-256, 64 hexadecimal digits) or 4 (SHA-384, 96 hexadecimal
  digits). The panel does not take the digest type 1 (SHA-1), because it is not safe.
- The panel keeps the digest in upper case, with no spaces.

The panel does not remove the last NS record of a name with DS records. Remove the DS records
of the name first. A DS record is useful only when the zone has DNSSEC.

## Record types at external DNS providers

An external DNS provider can take fewer record types than the panel. The form of a record
shows only the types of the provider of the zone.

| Provider | Record types |
| -------- | ------------ |
| Cloudflare | All the types of the panel. |
| Amazon Route 53 | All the types of the panel. The priority of an HTTPS or SVCB record is from 0 to 32767. A value has up to 4000 characters in the form of a zone file. |
| PowerDNS | All the types of the panel. The server must have the version 4.4 or later. |
| Hetzner | All the types of the panel. |
| DigitalOcean | A, AAAA, CNAME, MX, TXT, SRV, CAA and NS. |

The panel refuses a record above the limits of the provider of the zone when you save it.

A zone moves to a provider only when the provider takes the types and the values of all its
records. Remove or change the other records first. When a zone comes from a provider, the
panel copies the records of its types, and it shows the other records as skipped.

An HTTPS or SVCB record at a provider can have a parameter that the panel does not take, for
example `dohpath`. The panel shows the record as skipped, and the sync does not change or remove
it. Route 53, PowerDNS and Hetzner keep one record set for each name and type. At these
providers, the panel cannot have HTTPS or SVCB records with the same name and type: the sync
fails until you remove the record set at the provider or the records in the panel.

## Zone files

The import of a zone file reads DS, TLSA, HTTPS and SVCB records in the form of BIND:

- A DS record can have the name of its algorithm, for example `ECDSAP256SHA256` for 13.
- The digest of a DS record and the data of a TLSA record can be in more than one part.
- The parameters of an HTTPS or SVCB record can have quotation marks, for example
  `alpn="h3,h2"`. The panel removes them.
- The panel imports a DS record after the NS records of the file. Thus the NS records can come
  after the DS record in the file.

The export writes the records in the same form as the DNS servers of the panel. A host name has
a dot at the end, and the parameters have no quotation marks.
