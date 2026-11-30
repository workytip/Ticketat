package httpapi

import (
	"net/http"
	"strings"
)

// messages are the API's texts (api/lang/*/check_in.php before check-in moved here), so a
// scanner shows the same words whichever service answered. Arabic when the scanner asks
// for it with Accept-Language, as the API does.
var messages = map[string]map[string]string{
	"en": {
		"invalid_badge":        "This is not a valid badge. It may be damaged or forged.",
		"other_event":          "This badge is for another event.",
		"not_confirmed":        "This registration is :status and cannot enter.",
		"closed":               "Check-in is closed for this event.",
		"already":              "Already checked in at :time:gate.",
		"at_gate":              " (:gate)",
		"unknown_registration": "This registration is not known to the check-in service yet.",
		"unknown_reference":    "No registration with this reference for this event.",
		"no_pass":              "Your gate pass is missing or has expired. Open the scanner again.",
		"unavailable":          "Check-in is temporarily unavailable. Try again.",
		"invalid_body":         "Send the scanned QR code as \"qr\", or the reference as \"reference\".",
		"qr_or_reference":      "Send either qr or reference.",
		"too_long":             "The :field may not be greater than :max characters.",
		"server_error":         "Something went wrong.",
	},
	"ar": {
		"invalid_badge":        "هذا البادج غير صالح. قد يكون تالفًا أو مزورًا.",
		"other_event":          "هذا البادج لفعالية أخرى.",
		"not_confirmed":        "هذا التسجيل حالته :status ولا يمكنه الدخول.",
		"closed":               "تسجيل الدخول مغلق لهذه الفعالية.",
		"already":              "تم تسجيل دخوله بالفعل الساعة :time:gate.",
		"at_gate":              " (:gate)",
		"unknown_registration": "هذا التسجيل لم يصل إلى خدمة تسجيل الدخول بعد.",
		"unknown_reference":    "لا يوجد تسجيل بهذا الرقم لهذه الفعالية.",
		"no_pass":              "تصريح البوابة غير موجود أو انتهت صلاحيته. افتح الماسح مرة أخرى.",
		"unavailable":          "تسجيل الدخول غير متاح مؤقتًا. حاول مرة أخرى.",
		"invalid_body":         "أرسل محتوى رمز QR في \"qr\" أو رقم التسجيل في \"reference\".",
		"qr_or_reference":      "أرسل qr أو reference، وليس الاثنين.",
		"too_long":             "يجب ألا يزيد :field عن :max حرفًا.",
		"server_error":         "حدث خطأ ما.",
	},
}

// language is "ar" when the request prefers Arabic, otherwise "en".
func language(r *http.Request) string {
	if strings.HasPrefix(strings.ToLower(strings.TrimSpace(r.Header.Get("Accept-Language"))), "ar") {
		return "ar"
	}

	return "en"
}

// t returns the message in the request's language, with ":name" placeholders replaced
// (pairs: name, value).
func t(r *http.Request, key string, replace ...string) string {
	text := messages[language(r)][key]
	for i := 0; i+1 < len(replace); i += 2 {
		text = strings.ReplaceAll(text, ":"+replace[i], replace[i+1])
	}

	return text
}
