// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Icon registry for integriq (ADR-077 semantic icon vocabulary).
//
// CnAppNav, CnIcon, CnIndexPage / CnDetailPage headers and empty states resolve
// an `icon` by PascalCase name through the registry that `registerIcons()`
// populates. A name that is not registered renders NO icon in the navigation —
// not a fallback glyph — so this file must cover every `icon` the manifests and
// register files name. Keep it in sync when you add a menu entry.
//
// Generated from the app's own manifests; every name is verified to exist in
// vue-material-design-icons.

import AccountArrowRightOutline from 'vue-material-design-icons/AccountArrowRightOutline.vue'
import AccountBoxOutline from 'vue-material-design-icons/AccountBoxOutline.vue'
import AccountGroup from 'vue-material-design-icons/AccountGroup.vue'
import AccountKeyOutline from 'vue-material-design-icons/AccountKeyOutline.vue'
import AccountMultipleOutline from 'vue-material-design-icons/AccountMultipleOutline.vue'
import AccountNetworkOutline from 'vue-material-design-icons/AccountNetworkOutline.vue'
import AccountVoice from 'vue-material-design-icons/AccountVoice.vue'
import AlertCircleOutline from 'vue-material-design-icons/AlertCircleOutline.vue'
import AlertOutline from 'vue-material-design-icons/AlertOutline.vue'
import Api from 'vue-material-design-icons/Api.vue'
import ApiOff from 'vue-material-design-icons/ApiOff.vue'
import ApplicationOutline from 'vue-material-design-icons/ApplicationOutline.vue'
import ArrowDown from 'vue-material-design-icons/ArrowDown.vue'
import ArrowUp from 'vue-material-design-icons/ArrowUp.vue'
import Bank from 'vue-material-design-icons/Bank.vue'
import BankOutline from 'vue-material-design-icons/BankOutline.vue'
import BankTransferIn from 'vue-material-design-icons/BankTransferIn.vue'
import Bell from 'vue-material-design-icons/Bell.vue'
import BellOutline from 'vue-material-design-icons/BellOutline.vue'
import BellRing from 'vue-material-design-icons/BellRing.vue'
import BellRingOutline from 'vue-material-design-icons/BellRingOutline.vue'
import BookOpenPageVariantOutline from 'vue-material-design-icons/BookOpenPageVariantOutline.vue'
import BookOpenVariant from 'vue-material-design-icons/BookOpenVariant.vue'
import BookOpenVariantOutline from 'vue-material-design-icons/BookOpenVariantOutline.vue'
import Broadcast from 'vue-material-design-icons/Broadcast.vue'
import CalendarClock from 'vue-material-design-icons/CalendarClock.vue'
import Cancel from 'vue-material-design-icons/Cancel.vue'
import CardAccountDetailsOutline from 'vue-material-design-icons/CardAccountDetailsOutline.vue'
import ChartBoxOutline from 'vue-material-design-icons/ChartBoxOutline.vue'
import CheckboxMarkedCircleOutline from 'vue-material-design-icons/CheckboxMarkedCircleOutline.vue'
import CheckCircleOutline from 'vue-material-design-icons/CheckCircleOutline.vue'
import CheckDecagramOutline from 'vue-material-design-icons/CheckDecagramOutline.vue'
import ClipboardCheckOutline from 'vue-material-design-icons/ClipboardCheckOutline.vue'
import ClockOutline from 'vue-material-design-icons/ClockOutline.vue'
import ClockTimeFour from 'vue-material-design-icons/ClockTimeFour.vue'
import CloseCircleOutline from 'vue-material-design-icons/CloseCircleOutline.vue'
import Cloud from 'vue-material-design-icons/Cloud.vue'
import CloudDownloadOutline from 'vue-material-design-icons/CloudDownloadOutline.vue'
import CloudSearchOutline from 'vue-material-design-icons/CloudSearchOutline.vue'
import CloudSyncOutline from 'vue-material-design-icons/CloudSyncOutline.vue'
import CloudUploadOutline from 'vue-material-design-icons/CloudUploadOutline.vue'
import Cog from 'vue-material-design-icons/Cog.vue'
import CogOutline from 'vue-material-design-icons/CogOutline.vue'
import CreditCardOutline from 'vue-material-design-icons/CreditCardOutline.vue'
import CurrencyEur from 'vue-material-design-icons/CurrencyEur.vue'
import DatabaseArrowLeftOutline from 'vue-material-design-icons/DatabaseArrowLeftOutline.vue'
import DatabaseExportOutline from 'vue-material-design-icons/DatabaseExportOutline.vue'
import DatabaseImportOutline from 'vue-material-design-icons/DatabaseImportOutline.vue'
import DatabaseOutline from 'vue-material-design-icons/DatabaseOutline.vue'
import DatabaseSearchOutline from 'vue-material-design-icons/DatabaseSearchOutline.vue'
import DeleteOutline from 'vue-material-design-icons/DeleteOutline.vue'
import Download from 'vue-material-design-icons/Download.vue'
import Earth from 'vue-material-design-icons/Earth.vue'
import EarthArrowRight from 'vue-material-design-icons/EarthArrowRight.vue'
import Email from 'vue-material-design-icons/Email.vue'
import EmailAlertOutline from 'vue-material-design-icons/EmailAlertOutline.vue'
import EmailFast from 'vue-material-design-icons/EmailFast.vue'
import EmailOffOutline from 'vue-material-design-icons/EmailOffOutline.vue'
import EmailOutline from 'vue-material-design-icons/EmailOutline.vue'
import EyeOutline from 'vue-material-design-icons/EyeOutline.vue'
import FileCheckOutline from 'vue-material-design-icons/FileCheckOutline.vue'
import FileCogOutline from 'vue-material-design-icons/FileCogOutline.vue'
import FileDocumentMultipleOutline from 'vue-material-design-icons/FileDocumentMultipleOutline.vue'
import FileDocumentOutline from 'vue-material-design-icons/FileDocumentOutline.vue'
import FileSendOutline from 'vue-material-design-icons/FileSendOutline.vue'
import FileXmlBox from 'vue-material-design-icons/FileXmlBox.vue'
import Filter from 'vue-material-design-icons/Filter.vue'
import FolderOutline from 'vue-material-design-icons/FolderOutline.vue'
import FormatListCheckbox from 'vue-material-design-icons/FormatListCheckbox.vue'
import FormSelect from 'vue-material-design-icons/FormSelect.vue'
import ForumOutline from 'vue-material-design-icons/ForumOutline.vue'
import Gauge from 'vue-material-design-icons/Gauge.vue'
import Gavel from 'vue-material-design-icons/Gavel.vue'
import HeartPulse from 'vue-material-design-icons/HeartPulse.vue'
import History from 'vue-material-design-icons/History.vue'
import HomeCityOutline from 'vue-material-design-icons/HomeCityOutline.vue'
import HospitalBoxOutline from 'vue-material-design-icons/HospitalBoxOutline.vue'
import InboxArrowDown from 'vue-material-design-icons/InboxArrowDown.vue'
import KeyChange from 'vue-material-design-icons/KeyChange.vue'
import KeyOutline from 'vue-material-design-icons/KeyOutline.vue'
import KeyPlus from 'vue-material-design-icons/KeyPlus.vue'
import LanConnect from 'vue-material-design-icons/LanConnect.vue'
import Laptop from 'vue-material-design-icons/Laptop.vue'
import LinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import MapMarkerOutline from 'vue-material-design-icons/MapMarkerOutline.vue'
import MapMarkerPath from 'vue-material-design-icons/MapMarkerPath.vue'
import MapMarkerRadiusOutline from 'vue-material-design-icons/MapMarkerRadiusOutline.vue'
import MedicalBag from 'vue-material-design-icons/MedicalBag.vue'
import MessageTextOutline from 'vue-material-design-icons/MessageTextOutline.vue'
import MonitorAccount from 'vue-material-design-icons/MonitorAccount.vue'
import OfficeBuildingOutline from 'vue-material-design-icons/OfficeBuildingOutline.vue'
import Package from 'vue-material-design-icons/Package.vue'
import PackageVariantClosed from 'vue-material-design-icons/PackageVariantClosed.vue'
import PauseCircleOutline from 'vue-material-design-icons/PauseCircleOutline.vue'
import Pencil from 'vue-material-design-icons/Pencil.vue'
import PencilOutline from 'vue-material-design-icons/PencilOutline.vue'
import PhoneLog from 'vue-material-design-icons/PhoneLog.vue'
import PlayCircleOutline from 'vue-material-design-icons/PlayCircleOutline.vue'
import PlayOutline from 'vue-material-design-icons/PlayOutline.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import PowerPlugOutline from 'vue-material-design-icons/PowerPlugOutline.vue'
import Refresh from 'vue-material-design-icons/Refresh.vue'
import Replay from 'vue-material-design-icons/Replay.vue'
import RocketLaunchOutline from 'vue-material-design-icons/RocketLaunchOutline.vue'
import RulerSquare from 'vue-material-design-icons/RulerSquare.vue'
import ScaleBalance from 'vue-material-design-icons/ScaleBalance.vue'
import SchoolOutline from 'vue-material-design-icons/SchoolOutline.vue'
import SendCheckOutline from 'vue-material-design-icons/SendCheckOutline.vue'
import SendOutline from 'vue-material-design-icons/SendOutline.vue'
import ServerNetwork from 'vue-material-design-icons/ServerNetwork.vue'
import ShieldAccountOutline from 'vue-material-design-icons/ShieldAccountOutline.vue'
import ShieldCheckOutline from 'vue-material-design-icons/ShieldCheckOutline.vue'
import ShieldKeyOutline from 'vue-material-design-icons/ShieldKeyOutline.vue'
import SignDirection from 'vue-material-design-icons/SignDirection.vue'
import Sitemap from 'vue-material-design-icons/Sitemap.vue'
import SitemapOutline from 'vue-material-design-icons/SitemapOutline.vue'
import SourceBranch from 'vue-material-design-icons/SourceBranch.vue'
import StoreOutline from 'vue-material-design-icons/StoreOutline.vue'
import SwapHorizontal from 'vue-material-design-icons/SwapHorizontal.vue'
import Sync from 'vue-material-design-icons/Sync.vue'
import SyncCircle from 'vue-material-design-icons/SyncCircle.vue'
import TableArrowRight from 'vue-material-design-icons/TableArrowRight.vue'
import TagOutline from 'vue-material-design-icons/TagOutline.vue'
import TextBoxOutline from 'vue-material-design-icons/TextBoxOutline.vue'
import Timeline from 'vue-material-design-icons/Timeline.vue'
import ToggleSwitchOffOutline from 'vue-material-design-icons/ToggleSwitchOffOutline.vue'
import ToggleSwitchOutline from 'vue-material-design-icons/ToggleSwitchOutline.vue'
import TransitConnectionVariant from 'vue-material-design-icons/TransitConnectionVariant.vue'
import Translate from 'vue-material-design-icons/Translate.vue'
import Update from 'vue-material-design-icons/Update.vue'
import Upload from 'vue-material-design-icons/Upload.vue'
import VectorPolylinePlus from 'vue-material-design-icons/VectorPolylinePlus.vue'
import ViewColumnOutline from 'vue-material-design-icons/ViewColumnOutline.vue'
import ViewDashboardOutline from 'vue-material-design-icons/ViewDashboardOutline.vue'
import ViewGridOutline from 'vue-material-design-icons/ViewGridOutline.vue'
import Webhook from 'vue-material-design-icons/Webhook.vue'

export default {
	AccountArrowRightOutline,
	AccountBoxOutline,
	AccountGroup,
	AccountKeyOutline,
	AccountMultipleOutline,
	AccountNetworkOutline,
	AccountVoice,
	AlertCircleOutline,
	AlertOutline,
	Api,
	ApiOff,
	ApplicationOutline,
	ArrowDown,
	ArrowUp,
	Bank,
	BankOutline,
	BankTransferIn,
	Bell,
	BellOutline,
	BellRing,
	BellRingOutline,
	BookOpenPageVariantOutline,
	BookOpenVariant,
	BookOpenVariantOutline,
	Broadcast,
	CalendarClock,
	Cancel,
	CardAccountDetailsOutline,
	ChartBoxOutline,
	CheckCircleOutline,
	CheckDecagramOutline,
	CheckboxMarkedCircleOutline,
	ClipboardCheckOutline,
	ClockOutline,
	ClockTimeFour,
	CloseCircleOutline,
	Cloud,
	CloudDownloadOutline,
	CloudSearchOutline,
	CloudSyncOutline,
	CloudUploadOutline,
	Cog,
	CogOutline,
	CreditCardOutline,
	CurrencyEur,
	DatabaseArrowLeftOutline,
	DatabaseExportOutline,
	DatabaseImportOutline,
	DatabaseOutline,
	DatabaseSearchOutline,
	DeleteOutline,
	Download,
	Earth,
	EarthArrowRight,
	Email,
	EmailAlertOutline,
	EmailFast,
	EmailOffOutline,
	EmailOutline,
	EyeOutline,
	FileCheckOutline,
	FileCogOutline,
	FileDocumentMultipleOutline,
	FileDocumentOutline,
	FileSendOutline,
	FileXmlBox,
	Filter,
	FolderOutline,
	FormSelect,
	FormatListCheckbox,
	ForumOutline,
	Gauge,
	Gavel,
	HeartPulse,
	History,
	HomeCityOutline,
	HospitalBoxOutline,
	InboxArrowDown,
	KeyChange,
	KeyOutline,
	KeyPlus,
	LanConnect,
	Laptop,
	LinkVariant,
	MapMarkerOutline,
	MapMarkerPath,
	MapMarkerRadiusOutline,
	MedicalBag,
	MessageTextOutline,
	MonitorAccount,
	OfficeBuildingOutline,
	Package,
	PackageVariantClosed,
	PauseCircleOutline,
	Pencil,
	PencilOutline,
	PhoneLog,
	PlayCircleOutline,
	PlayOutline,
	Plus,
	PowerPlugOutline,
	Refresh,
	Replay,
	RocketLaunchOutline,
	RulerSquare,
	ScaleBalance,
	SchoolOutline,
	SendCheckOutline,
	SendOutline,
	ServerNetwork,
	ShieldAccountOutline,
	ShieldCheckOutline,
	ShieldKeyOutline,
	SignDirection,
	Sitemap,
	SitemapOutline,
	SourceBranch,
	StoreOutline,
	SwapHorizontal,
	Sync,
	SyncCircle,
	TableArrowRight,
	TagOutline,
	TextBoxOutline,
	Timeline,
	ToggleSwitchOffOutline,
	ToggleSwitchOutline,
	TransitConnectionVariant,
	Translate,
	Update,
	Upload,
	VectorPolylinePlus,
	ViewColumnOutline,
	ViewDashboardOutline,
	ViewGridOutline,
	Webhook,
}
