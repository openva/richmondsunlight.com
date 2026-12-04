/* The password strength meter, on the registration and account pages. It uses zxcvbn-ts, with
   its common and English dictionaries (loaded by those pages). */
$(document).ready(function() {

    var strength = {
            0: "Worst ☹",
            1: "Bad ☹",
            2: "Weak ☹",
            3: "Good ☺",
            4: "Strong ☻"
    }

    var zxcvbn = new zxcvbnts.core.ZxcvbnFactory({
        translations: zxcvbnts["language-en"].translations,
        graphs: zxcvbnts["language-common"].adjacencyGraphs,
        dictionary: Object.assign({}, zxcvbnts["language-common"].dictionary, zxcvbnts["language-en"].dictionary)
    });

    var password = document.getElementById("password");
    var meter = document.getElementById("password-strength-meter");
    var text = document.getElementById("password-strength-text");

    password.addEventListener("input", function()
    {
        var val = password.value;
        var result = zxcvbn.check(val);

        // Update the password strength meter
        meter.value = result.score;

        // Update the text indicator
        if(val !== "") {
            var feedback = [result.feedback.warning].concat(result.feedback.suggestions)
                .filter(function(s) { return s; }).join(" ");
            text.innerHTML = "Strength: <strong>" + strength[result.score] + "</strong>";
            $("<span class='feedback'></span>").text(feedback).appendTo(text);
        }
        else {
            text.innerHTML = "";
        }
    });
});
