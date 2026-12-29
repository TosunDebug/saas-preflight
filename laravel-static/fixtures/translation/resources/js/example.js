const example = "trans('messages.fake_js')";
// trans('messages.fake_comment');
const regular = /trans\('messages.fake_regex'\)/;
const templated = `trans('messages.fake_template')`;
trans('messages.only_server');
__('messages.nested.label', {});
trans(dynamicKey, { name: "demo" });
