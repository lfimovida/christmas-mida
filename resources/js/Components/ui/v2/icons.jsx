// LF-1681 (Plataforma 2.0, A2) — o conjunto de ícones do Design System 2.0
// (Figma 703-851, «Ícones»): Lucide, grelha de 24 px, traço de 2 px. A chave é
// o nome que o Figma mostra por baixo de cada ícone (Icon/<nome>); o valor é o
// componente lucide-react que o desenha. Um ícone que não está aqui não é do
// 2.0: Icons.jsx e IconLF/* ficam só onde o Lucide não tem equivalente.
import React from "react";
import {
    AlertCircle, AlertTriangle, ArrowLeft, ArrowRight, ArrowUpDown, ArrowUpRight,
    BarChart, Bell, Building, Calculator, Calendar, Car, Check, CheckCircle,
    ChevronDown, ChevronLeft, ChevronRight, ChevronUp, Clock, Command, Copy,
    CreditCard, Download, Euro, Eye, FilePlus, FileText, Filter, Folder,
    GraduationCap, HelpCircle, Home, Image, Inbox, Info, Landmark, LayoutGrid,
    List, Lock, LogOut, Mail, MapPin, Menu, MessageCircle, Mic, Minus,
    MoreHorizontal, MoreVertical, Paperclip, Pencil, Phone, Plus, Receipt,
    RefreshCw, Search, Send, Settings, ShieldCheck, Sparkles, Star, Tag, Target,
    Trash, TrendingDown, TrendingUp, Undo, Upload, User, UserPlus, Users, Video,
    WifiOff, X,
} from "lucide-react";

export const ICONS = {
    plus: Plus,
    minus: Minus,
    x: X,
    check: Check,
    "chevron-down": ChevronDown,
    "chevron-up": ChevronUp,
    "chevron-left": ChevronLeft,
    "chevron-right": ChevronRight,
    "arrow-right": ArrowRight,
    "arrow-left": ArrowLeft,
    "arrow-up-right": ArrowUpRight,
    "arrow-up-down": ArrowUpDown,
    "trending-up": TrendingUp,
    "trending-down": TrendingDown,
    search: Search,
    bell: Bell,
    sparkles: Sparkles,
    home: Home,
    "layout-grid": LayoutGrid,
    "bar-chart": BarChart,
    users: Users,
    user: User,
    "user-plus": UserPlus,
    folder: Folder,
    "file-text": FileText,
    "file-plus": FilePlus,
    calculator: Calculator,
    calendar: Calendar,
    clock: Clock,
    phone: Phone,
    mail: Mail,
    "message-circle": MessageCircle,
    send: Send,
    mic: Mic,
    video: Video,
    pencil: Pencil,
    copy: Copy,
    trash: Trash,
    eye: Eye,
    "more-vertical": MoreVertical,
    "more-horizontal": MoreHorizontal,
    download: Download,
    upload: Upload,
    paperclip: Paperclip,
    filter: Filter,
    list: List,
    menu: Menu,
    euro: Euro,
    receipt: Receipt,
    "credit-card": CreditCard,
    landmark: Landmark,
    "alert-triangle": AlertTriangle,
    "alert-circle": AlertCircle,
    info: Info,
    "check-circle": CheckCircle,
    "help-circle": HelpCircle,
    "shield-check": ShieldCheck,
    lock: Lock,
    settings: Settings,
    "log-out": LogOut,
    undo: Undo,
    refresh: RefreshCw,
    tag: Tag,
    star: Star,
    target: Target,
    "graduation-cap": GraduationCap,
    "map-pin": MapPin,
    image: Image,
    command: Command,
    "wifi-off": WifiOff,
    inbox: Inbox,
    car: Car,
    building: Building,
};

// Tamanhos do Figma: 14 botões pequenos · 16 botões e tabelas · 18 botões
// grandes e mosaicos · 22 barra de separadores · 32 estados vazios.
export const ICON_SIZES = { xs: 14, sm: 16, md: 18, tab: 22, empty: 32 };

/**
 * <Icon name="search" size="sm" /> — traço de 2 px, cor do texto à volta
 * (currentColor). Decorativo por omissão (aria-hidden); com `label` passa a
 * ter nome para o leitor de ecrã.
 */
export function Icon({ name, size = "sm", label, className, ...rest }) {
    const Glyph = ICONS[name];
    if (!Glyph) {
        throw new Error(`Icon: «${name}» não é um ícone do Design System 2.0 (ui/v2/icons.jsx)`);
    }
    const px = ICON_SIZES[size] ?? size;
    return (
        <Glyph
            width={px}
            height={px}
            strokeWidth={2}
            className={className}
            aria-hidden={label ? undefined : true}
            aria-label={label}
            role={label ? "img" : undefined}
            focusable="false"
            {...rest}
        />
    );
}
