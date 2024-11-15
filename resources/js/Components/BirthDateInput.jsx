import React from "react";
import InputMask from "react-input-mask";

const BirthDateInput = () => {
  return (
    <InputMask
      mask="99/99/9999"
      placeholder="DD / MM / YYYY"
      className="bg-[#F2F2F2] placeholder-gray-500 text-gray-800 border border-gray-300 rounded p-2 w-48 text-center"
    />
  );
};

export default BirthDateInput;
