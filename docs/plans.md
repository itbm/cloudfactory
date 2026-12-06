# Plans

A plan sets the limits and the features of the customers that have it. An administrator makes
the plans in **Plans**. A reseller gives its customers the plans that the administrator allows.

Each customer has a plan. Each website and each database server also has a plan. A new
website gets the plan of its customer. An administrator or the reseller of the customer can
give a website a different plan.

## Counts of a customer

A plan sets the largest number of these items of a customer:

- Websites. A staging copy and a preview of a pull request are also websites.
- Database servers.
- S3 buckets (`storage_buckets`). The default is 0, which turns S3 storage off.
- S3 storage (`storage_bytes`): the total disk limit of the storage instances. The default is
  10 GB.
- Mailboxes, and the total size of the mailboxes.
- DNS zones.
- Named networks, in addition to the network "default".

The use of the customers of a reseller also counts against the plan of the reseller. The S3
storage is different: it applies to each customer alone. Refer to
[storage.md](storage.md#plan-limits).

## Limits of each website

The plan of a website sets these limits of the container of the website:

- CPU, in vCPU.
- Memory. The website cannot use swap.
- Disk space.
- Disk I/O: the bytes of each second that the website reads and writes.
- Disk operations (IOPS): the read and the write operations of each second. 0 is no limit.
- Files: the number of files and directories (inodes). 0 is one file for each 4 KiB of the disk
  limit, and not less than 65,536 files. A limit that is not 0 must be 10,000 files or more.
- Processes.
- Bandwidth: the traffic of each calendar month. 0 is no limit. The panel shows the traffic and
  sends an alert near the limit. It does not stop the website.

An administrator can give one website its own limits on the **Settings** tab of the website.
When the plan changes, a website with its own limits keeps them.

The agent applies the disk I/O and the IOPS limits only when it knows the disk of the websites.
It applies the file limit with the user quota of the website user. A website with a disk image
in place of a user quota has its own file system, and the file limit does not apply. Refer to
[architecture.md](architecture.md#disk-limit-of-a-website).

## Features

A plan has a switch for each of these features. Each switch is on in a new plan. Each item
gives what occurs when the switch is off.

- **DNS hosting** (`dns`): the customer cannot make a DNS zone or change a zone. The panel
  still changes the records of the websites in the zones.

- **Email** (`email`): the customer cannot add a mail domain, a mailbox or an alias. The
  mailboxes that it has continue to operate.

- **Git deploys** (`git_deploys`): a website cannot connect a repository, start a deploy or
  change its previews. The webhook and the branch checks do not start a deploy.

- **Restore by owners** (`self_restore`): an owner cannot restore a website or a mailbox from
  a backup. Administrators and resellers can always restore.

- **Staging copies** (`staging`): nobody can make a staging copy of a website.

- **Web terminal and commands** (`terminal`): nobody can open the web terminal or run a
  command in the container of a website.

- **Visitor statistics** (`visitor_stats`): nobody can turn on the visitor statistics of a
  website. Statistics that are on stay on, and a user can turn them off. Refer to
  [visitor-statistics.md](visitor-statistics.md).

- **WordPress** (`wordpress`): the panel does not install WordPress, and the WordPress tools
  of a website do not operate.

A switch of a website uses the plan of the website. A switch of a customer (`dns`, `email`)
uses the plan of the customer. For a customer of a reseller, the plan of the reseller must also
have the switch on: a reseller cannot give a feature that its own plan does not have.

The switches apply to all users, also to administrators, because they are a part of the plan of
the website. To use a feature that the plan does not have, give the website or the customer a
different plan. The switch `self_restore` is different: it applies only to owners.

A plan also has these limits:

- **Log forwarders** (`log_forwarders`): the number of log forwarders of each website, from 0
  to 10. The default is 3. 0 turns off log forwarding. Refer to
  [log-forwarding.md](log-forwarding.md).

To see the switches and the limits that a plan can set, use `GET /v1/plan-features` or
`cf plans features`. The customer sees the features of its plan on the **My account** page.

## New WordPress sites

A plan can install plugins and a theme from WordPress.org in each new WordPress site of the
plan. Refer to [wordpress.md](wordpress.md#defaults-of-a-plan).

## Add a switch or a limit

Refer to [development.md](development.md#plan-features).
