MedLink API Documentation


GET
patient_login_verify
http://localhost:8000/api/patient/me

in splash screen
if Token found and correct => login directly to home screen
else move to login screen to input name and phone

AuthorizationBearer TokenToken{{authorization_secret}}

```Dart code Example
var headers = {
  'Authorization': '[[Authorization-masked-secret]]'
};
var request = http.Request('GET', Uri.parse('http://localhost:8000/api/patient/me'));

request.headers.addAll(headers);

http.StreamedResponse response = await request.send();

if (response.statusCode == 200) {
  print(await response.stream.bytesToString());
}
else {
  print(response.reasonPhrase);
}
```


-------------------------------
POST
login_request_OTP
http://localhost:8000/api/patient/auth/request-otp

in login screen
when click on submit button for move to verify otp screen


AuthorizationBearer TokenToken{{authorization_secret}}Bodyraw (json)json
Plain Text
{
    "phone": "09824926899",
    "full_name": "Test Patient2"
}


```Dart code Example
var headers = {
  'Content-Type': 'application/json',
  'Authorization': '[[Authorization-masked-secret]]'
};
var request = http.Request('POST', Uri.parse('http://localhost:8000/api/patient/auth/request-otp'));
request.body = json.encode({
  "phone": "09824926899",
  "full_name": "Test Patient2"
});
request.headers.addAll(headers);

http.StreamedResponse response = await request.send();

if (response.statusCode == 200) {
  print(await response.stream.bytesToString());
}
else {
  print(response.reasonPhrase);
}
```


-------------------------------------==
POST
verify_OTP
http://localhost:8000/api/patient/auth/verify-otp

Bodyraw (json)json
Plain Text
{
    "phone": "09824926899",
    "code": "958203"
}


```Dart code example
var headers = {
  'Content-Type': 'application/json'
};
var request = http.Request('POST', Uri.parse('http://localhost:8000/api/patient/auth/verify-otp'));
request.body = json.encode({
  "phone": "09824926899",
  "code": "958203"
});
request.headers.addAll(headers);

http.StreamedResponse response = await request.send();

if (response.statusCode == 200) {
  print(await response.stream.bytesToString());
}
else {
  print(response.reasonPhrase);
}
```