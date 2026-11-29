// The icons of the links in the menu (lib/roles.ts). Keep one icon on each line, in
// alphabetical order, so that two pull requests that add icons do not conflict.

import {
  Activity,
  BellRing,
  Boxes,
  CircleUser,
  Container,
  Database,
  FolderInput,
  FolderOpen,
  Gauge,
  Globe,
  HeartPulse,
  History,
  Layers,
  ListChecks,
  Mail,
  Network,
  Package,
  Palette,
  Puzzle,
  Server,
  Settings2,
  Share2,
  ShieldCheck,
  Signpost,
  Tags,
  Users,
} from "lucide-react";
import type { ReactNode } from "react";

export const NAV_ICONS = {
  account: <CircleUser size={18} />,
  alerts: <BellRing size={18} />,
  apps: <Boxes size={18} />,
  backups: <History size={18} />,
  brand: <Palette size={18} />,
  certificates: <ShieldCheck size={18} />,
  containerImages: <Container size={18} />,
  customers: <Users size={18} />,
  databases: <Database size={18} />,
  dns: <Signpost size={18} />,
  email: <Mail size={18} />,
  files: <FolderOpen size={18} />,
  imports: <FolderInput size={18} />,
  jobs: <Activity size={18} />,
  network: <Network size={18} />,
  networks: <Share2 size={18} />,
  overview: <Gauge size={18} />,
  packs: <Package size={18} />,
  plans: <Tags size={18} />,
  plugins: <Puzzle size={18} />,
  servers: <Server size={18} />,
  settings: <Settings2 size={18} />,
  setup: <ListChecks size={18} />,
  updates: <Layers size={18} />,
  uptime: <HeartPulse size={18} />,
  websites: <Globe size={18} />,
} satisfies Record<string, ReactNode>;

/** The name of an icon of the menu. */
export type NavIcon = keyof typeof NAV_ICONS;
