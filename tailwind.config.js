import defaultTheme from "tailwindcss/defaultTheme";
import forms from "@tailwindcss/forms";

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        "./vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php",
        "./storage/framework/views/*.php",
        "./resources/views/**/*.blade.php",
        "./resources/js/**/*.jsx",
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ["Bw Modelica SS02", ...defaultTheme.fontFamily.sans],
            },
            colors: {
                "lf-blue": "#00A4DF",
                "lf-orange": "#FE690A",
                "lf-gray": "#F4F4F4",
                'lf-light-gray': "#F2F2F2",
            },
        },
    },

    plugins: [forms],
};
