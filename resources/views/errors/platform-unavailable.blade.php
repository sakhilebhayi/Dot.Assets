{{--
  R-61: shown with a 503 when InfoDot has switched Dot.Assets off (maintenance or unavailable). Same plain, standalone frame as errors/503: it reads no store, order or
  account, and nothing already recorded is changed. $message is InfoDot's own wording (escaped here).
--}}
<x-error-layout :code="503" heading="Dot.Assets is not available right now" :message="($message ?? 'Dot.Assets is temporarily unavailable.').' Everything in the register is kept exactly as it is.'" />
