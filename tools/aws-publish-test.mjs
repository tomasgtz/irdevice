// Tests the AWS IoT Core HTTPS publish API with your IAM access key, independent of the PHP backend.
// Uses the same SigV4 steps as backend/src/Mqtt.php and tries both signing service names.
//
//   PowerShell:
//     $env:AWS_IOT_ENDPOINT = 'xxxx-ats.iot.us-east-1.amazonaws.com'
//     $env:AWS_REGION = 'us-east-1'
//     $env:AWS_ACCESS_KEY_ID = '...'; $env:AWS_SECRET_ACCESS_KEY = '...'
//     node tools/aws-publish-test.mjs [topic]          (default topic: irdev/IR-REAL01/cmd)
//
// Keys come from environment variables only (never put them in the command line or in the repo).
import crypto from 'node:crypto';

const { AWS_IOT_ENDPOINT: host, AWS_REGION: region, AWS_ACCESS_KEY_ID: ak, AWS_SECRET_ACCESS_KEY: sk } = process.env;
if (!host || !region || !ak || !sk) {
  console.error('Set AWS_IOT_ENDPOINT, AWS_REGION, AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY first (see header of this file).');
  process.exit(1);
}
const topic = process.argv[2] || 'irdev/IR-REAL01/cmd';
const body = JSON.stringify({ cmd: 'test' });

const hmac = (k, d) => crypto.createHmac('sha256', k).update(d).digest();
const sha = (d) => crypto.createHash('sha256').update(d).digest('hex');

async function tryService(service) {
  const amzDate = new Date().toISOString().replace(/[:-]|\.\d{3}/g, '');
  const day = amzDate.slice(0, 8);
  const enc2 = (s) => encodeURIComponent(encodeURIComponent(s));
  const path = '/topics/' + topic.split('/').map(encodeURIComponent).join('/');
  const canonicalUri = '/topics/' + topic.split('/').map(enc2).join('/');
  const scope = `${day}/${region}/${service}/aws4_request`;
  const signed = 'content-type;host;x-amz-date';
  const canonical = `POST\n${canonicalUri}\nqos=1\ncontent-type:application/json\nhost:${host}\nx-amz-date:${amzDate}\n\n${signed}\n${sha(body)}`;
  const sts = `AWS4-HMAC-SHA256\n${amzDate}\n${scope}\n${sha(canonical)}`;
  let k = hmac('AWS4' + sk, day);
  k = hmac(k, region); k = hmac(k, service); k = hmac(k, 'aws4_request');
  const signature = crypto.createHmac('sha256', k).update(sts).digest('hex');
  const res = await fetch(`https://${host}${path}?qos=1`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-Amz-Date': amzDate,
      Authorization: `AWS4-HMAC-SHA256 Credential=${ak}/${scope}, SignedHeaders=${signed}, Signature=${signature}`,
    },
    body,
  });
  console.log(`service "${service}": HTTP ${res.status}  errortype=${res.headers.get('x-amzn-errortype') ?? '-'}  body=${await res.text()}`);
  return res.ok;
}

console.log(`Publishing to ${topic} via https://${host} (region ${region})`);
for (const s of ['iotdata', 'iotdevicegateway']) {
  if (await tryService(s)) { console.log(`OK: "${s}" works. Check the AWS MQTT test client (subscribe to irdev/#).`); process.exit(0); }
}
console.log('Both failed: the problem is the credentials, the IAM policy, the endpoint or the region - not the PHP code.');
process.exit(2);
